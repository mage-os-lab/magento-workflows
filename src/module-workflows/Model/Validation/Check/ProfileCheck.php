<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Rule\AttributeClassifier;
use MageOS\Workflows\Model\Trigger\SnapshotShapeProvider;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * What a digest can't do. Its run has no single record, so
 *
 * - there is no step that waits for an event
 * - a step has to work without a record (BatchCapableActionInterface), except inside a loop
 * - conditions can only use what comes with the event
 *
 * Other workflows have no such profile (di.xml).
 */
class ProfileCheck implements CheckInterface
{
    public const CODE_STEP_TYPE_FORBIDDEN = 'PROFILE_STEP_TYPE_FORBIDDEN';
    public const CODE_ACTION_FORBIDDEN = 'PROFILE_ACTION_FORBIDDEN';
    public const CODE_ACTION_NOT_BATCH_CAPABLE = 'PROFILE_ACTION_NOT_BATCH_CAPABLE';
    public const CODE_CONDITION_NOT_IN_SNAPSHOT = 'PROFILE_CONDITION_NOT_IN_SNAPSHOT';

    /**
     * @param array<string, array{
     *     step_types?: string[],
     *     actions?: string[],
     *     require_batch_capable_actions?: bool,
     *     require_in_snapshot_conditions?: bool
     * }> $profiles workflow kind => profile; a kind with no entry is unrestricted
     */
    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly AttributeClassifier $attributeClassifier,
        private readonly SnapshotShapeProvider $snapshotShapeProvider,
        private readonly array $profiles = []
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        $profile = $this->profiles[$context->getWorkflowKind()] ?? null;
        if ($definition === null || $profile === null) {
            return [];
        }

        $messages = [];
        $allowedTypes = $profile['step_types'] ?? null;
        $allowedActions = $profile['actions'] ?? null;
        $requireBatchCapable = (bool) ($profile['require_batch_capable_actions'] ?? false);
        $loopSteps = $this->getLoopSteps($definition);

        foreach ($definition->getSteps() as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            $type = (string) ($step['type'] ?? '');

            if (is_array($allowedTypes) && !in_array($type, $allowedTypes, true)) {
                $messages[] = ValidationMessage::error(
                    self::CODE_STEP_TYPE_FORBIDDEN,
                    (string) __('This kind of workflow can\'t have such a step. Delete it.'),
                    $stepKey
                );
            }

            if ($type === Definition::STEP_ACTION) {
                $action = (string) ($step['action'] ?? '');
                if (is_array($allowedActions) && !in_array($action, $allowedActions, true)) {
                    $messages[] = ValidationMessage::error(
                        self::CODE_ACTION_FORBIDDEN,
                        (string) __('This kind of workflow can\'t have such a step. Delete it.'),
                        $stepKey
                    );
                }
                if ($requireBatchCapable && !in_array($stepKey, $loopSteps, true) && !$this->isBatchCapable($action)) {
                    $messages[] = ValidationMessage::error(
                        self::CODE_ACTION_NOT_BATCH_CAPABLE,
                        (string) __(
                            'This step works with one record, but this workflow runs once for many of them. '
                            . 'Put it into a step "Repeat for each item".'
                        ),
                        $stepKey
                    );
                }
            }
        }

        if ((bool) ($profile['require_in_snapshot_conditions'] ?? false)) {
            foreach ($this->collectConditionMessages($subject, $definition, $context) as $message) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * @return string[]
     */
    private function getLoopSteps(Definition $definition): array
    {
        $loopSteps = [];
        foreach ($definition->getSteps() as $stepKey => $step) {
            if (($step['type'] ?? null) === Definition::STEP_FOREACH) {
                array_push($loopSteps, ...$definition->getLoopSteps((string) $stepKey));
            }
        }
        return $loopSteps;
    }

    private function isBatchCapable(string $actionCode): bool
    {
        if ($actionCode === '' || !$this->actionPool->has($actionCode)) {
            // Unknown actions are ActionCodesCheck's job; don't double-report here.
            return true;
        }
        return $this->actionPool->get($actionCode) instanceof BatchCapableActionInterface;
    }

    /**
     * Root conditions plus every embedded branch/switch gate must classify
     * fully in-snapshot.
     *
     * @return ValidationMessage[]
     */
    private function collectConditionMessages(
        ValidationSubject $subject,
        Definition $definition,
        ValidationContext $context
    ): array {
        $snapshotAttributes = $context->getEntityType() !== null
            ? $this->snapshotShapeProvider->getAttributes($context->getEntityType())
            : null;

        $messages = [];
        $rootIssue = $this->classifyIssue($subject->getConditionsSerialized(), $snapshotAttributes);
        if ($rootIssue !== null) {
            $messages[] = ValidationMessage::error(
                self::CODE_CONDITION_NOT_IN_SNAPSHOT,
                (string) __(
                    'The conditions of the start use %1. A workflow that runs once for many records can only '
                    . 'check what came with each of them.',
                    $rootIssue
                )
            );
        }

        foreach ($definition->getSteps() as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            $type = $step['type'] ?? null;
            if ($type === Definition::STEP_BRANCH) {
                $issue = $this->classifyIssue($step['conditions_serialized'] ?? null, $snapshotAttributes);
                if ($issue !== null) {
                    $messages[] = ValidationMessage::error(
                        self::CODE_CONDITION_NOT_IN_SNAPSHOT,
                        (string) __(
                            'The conditions use %1. A workflow that runs once for many records can only check '
                            . 'what came with each of them.',
                            $issue
                        ),
                        $stepKey
                    );
                }
            }
            if ($type === Definition::STEP_SWITCH) {
                foreach ((array) ($step['cases'] ?? []) as $case) {
                    if (!is_array($case)) {
                        continue;
                    }
                    $issue = $this->classifyIssue($case['conditions_serialized'] ?? null, $snapshotAttributes);
                    if ($issue !== null) {
                        $caseKey = (string) ($case['key'] ?? '');
                        $messages[] = ValidationMessage::error(
                            self::CODE_CONDITION_NOT_IN_SNAPSHOT,
                            (string) __(
                                'The path "%1" uses %2. A workflow that runs once for many records can only check '
                                . 'what came with each of them.',
                                StepNames::getPathName($step, $caseKey),
                                $issue
                            ),
                            $stepKey,
                            'case:' . $caseKey
                        );
                    }
                }
            }
        }

        return $messages;
    }

    /**
     * Returns a merchant-readable description of the first out-of-snapshot
     * reason (a forcing node type or an out-of-snapshot attribute), or null
     * when the tree is empty/absent or fully in-snapshot.
     *
     * @param string[]|null $snapshotAttributes null = shape unknown, skip
     *        per-attribute verification (still reject forcing node types)
     */
    private function classifyIssue(mixed $conditionsSerialized, ?array $snapshotAttributes): ?string
    {
        if (!is_scalar($conditionsSerialized) || trim((string) $conditionsSerialized) === '') {
            return null;
        }
        $tree = json_decode((string) $conditionsSerialized, true);
        if (!is_array($tree) || $tree === []) {
            return null;
        }

        $result = $this->attributeClassifier->classify($tree, $snapshotAttributes ?? []);
        if ($result['forcing_node_types'] !== []) {
            return (string) __('data of another record');
        }
        if ($snapshotAttributes !== null && $result['needs_hydration'] !== []) {
            return implode(', ', array_map(
                static fn (string $code): string => '"' . ucfirst(str_replace('_', ' ', $code)) . '"',
                $result['needs_hydration']
            ));
        }
        return null;
    }
}
