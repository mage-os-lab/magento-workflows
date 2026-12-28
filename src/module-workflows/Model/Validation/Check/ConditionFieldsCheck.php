<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\DryRun\RecentEntityProviderPool;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Variable\VariableCatalog;

/**
 * Conditions on fields the record doesn't have: a mistyped name, a deleted
 * attribute, a field of another kind of record. Such a field is always empty.
 */
class ConditionFieldsCheck implements CheckInterface
{
    public const CODE_FIELD_UNKNOWN = 'CONDITION_FIELD_UNKNOWN';

    public function __construct(
        private readonly ConditionMetaProvider $conditionMeta,
        private readonly ConditionTypeResolver $typeResolver,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly VariableCatalog $variableCatalog,
        private readonly RecentEntityProviderPool $recentRecords,
        private readonly EavConfig $eavConfig
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        if ((string) $subject->getEntityType() === '') {
            return [];
        }
        $messages = $this->checkTree($subject->getConditionsSerialized(), $subject);
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            if (($step['type'] ?? null) === Definition::STEP_BRANCH) {
                array_push($messages, ...$this->checkTree($step['conditions_serialized'] ?? null, $subject, $stepKey));
            }
            if (($step['type'] ?? null) !== Definition::STEP_SWITCH) {
                continue;
            }
            foreach (array_filter((array) ($step['cases'] ?? []), 'is_array') as $case) {
                array_push($messages, ...$this->checkTree(
                    $case['conditions_serialized'] ?? null,
                    $subject,
                    $stepKey,
                    'case:' . (string) ($case['key'] ?? '')
                ));
            }
        }
        return $messages;
    }

    /**
     * @return ValidationMessage[]
     */
    private function checkTree(
        mixed $serialized,
        ValidationSubject $subject,
        ?string $stepKey = null,
        ?string $edge = null
    ): array {
        $tree = is_string($serialized) ? json_decode($serialized, true) : null;
        if (!is_array($tree)) {
            return [];
        }
        $tree = $this->typeResolver->normalizeTree($tree);
        $unknown = array_unique($this->findUnknownFields($tree, $subject));

        return array_map(static fn (string $field): ValidationMessage => ValidationMessage::warning(
            self::CODE_FIELD_UNKNOWN,
            (string) __(
                'A condition uses "%1", but this workflow\'s records have no such field. It counts as empty.'
                . ' Choose another field or remove the condition.',
                $field
            ),
            $stepKey,
            $edge
        ), array_values($unknown));
    }

    /**
     * Fields the menus don't offer and values from the event, unless they are
     * described or a real record of the shop has them.
     *
     * @param array<string, mixed> $tree
     * @return string[]
     */
    private function findUnknownFields(array $tree, ValidationSubject $subject): array
    {
        $type = (string) $subject->getEntityType();
        $misfits = array_map(
            // A condition without a field of its own is known by its class only
            static fn (array $misfit): string => $misfit['attribute']
                ?: substr(strrchr('\\' . $misfit['type'], '\\'), 1),
            $this->conditionMeta->findMisfits($type, $tree)
        );
        $values = $this->getEventPaths($tree);
        if ($misfits === [] && $values === []) {
            return [];
        }

        $recordId = $this->recentRecords->getRecent($type, 1)[0]['id'] ?? 0;
        $isDescribed = $subject->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || $this->triggerRegistry->getByEvent((string) $subject->getTriggerRef()) !== null;
        if ($recordId === 0 || !$isDescribed) {
            $values = []; // nothing to compare with
        }
        $known = $this->getEavAttributes($type);
        foreach (array_unique([0, $recordId]) as $id) { // 0 = the described fields
            $known += $this->variableCatalog->getSamplePayload(
                (string) $subject->getTriggerType(),
                (string) $subject->getTriggerRef(),
                $type,
                $id
            );
        }
        return array_filter(
            [...$misfits, ...$values],
            static fn (string $field): bool => !array_key_exists(explode('.', $field)[0], $known)
        );
    }

    /**
     * A product or customer only has the attributes with a value
     *
     * @return array<string, int> attribute code => anything
     */
    private function getEavAttributes(string $entityType): array
    {
        try {
            return array_flip($this->eavConfig->getEntityAttributeCodes($entityType));
        } catch (LocalizedException) {
            return []; // orders and others have columns instead
        }
    }

    /**
     * @param array<string, mixed> $node
     * @return string[] paths without "trigger."
     */
    private function getEventPaths(array $node): array
    {
        $paths = [];
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $path = trim((string) (is_scalar($node['attribute'] ?? null) ? $node['attribute'] : ''));
        if ($path !== '' && is_a($type, TriggerData::class, true)) {
            $isVariable = $type !== TriggerData::class;
            if (!$isVariable || str_starts_with($path, 'trigger.')) {
                $paths[] = $isVariable ? substr($path, strlen('trigger.')) : $path;
            }
        }
        foreach (array_filter((array) ($node['conditions'] ?? []), 'is_array') as $child) {
            array_push($paths, ...$this->getEventPaths($child));
        }
        return $paths;
    }
}
