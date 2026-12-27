<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Finds ways through the steps that can't work:
 *
 *  - GRAPH_CYCLE (error): the steps go round in circles
 *  - GRAPH_UNREACHABLE_STEP: nothing leads to a step
 *  - GRAPH_DEAD_EDGE: a condition with nothing after it. Only a warning, because the
 *    form can create it.
 */
class GraphCheck implements CheckInterface
{
    public const CODE_CYCLE = 'GRAPH_CYCLE';
    public const CODE_UNREACHABLE_STEP = 'GRAPH_UNREACHABLE_STEP';
    public const CODE_DEAD_EDGE = 'GRAPH_DEAD_EDGE';

    private const BRANCHING_TYPES = [Definition::STEP_BRANCH, Definition::STEP_SWITCH];

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        if ($definition === null) {
            return [];
        }
        $entry = $definition->getEntryKey();
        if ($entry === null) {
            return [];
        }

        $messages = [];
        $path = [];
        $visited = [];
        $this->walk($definition, $entry, $path, $visited, $messages);

        foreach (array_diff_key($definition->getSteps(), $visited) as $stepKey => $step) {
            $messages[] = ValidationMessage::warning(
                self::CODE_UNREACHABLE_STEP,
                (string) __('This step isn\'t connected, so it never runs.'),
                (string) $stepKey
            );
        }

        foreach ($definition->getSteps() as $stepKey => $step) {
            $stepKey = (string) $stepKey;
            $type = $step['type'] ?? null;
            if (in_array($type, self::BRANCHING_TYPES, true)
                && array_filter($definition->getStepEdges($stepKey), static fn ($t) => $t !== null) === []
            ) {
                $messages[] = ValidationMessage::warning(
                    self::CODE_DEAD_EDGE,
                    (string) ($type === Definition::STEP_BRANCH
                        ? __('Nothing happens after this check yet. Add a step under Yes or No.')
                        : __('Nothing happens after this check yet. Add a step below one of its paths.')),
                    $stepKey
                );
            }
        }

        return $messages;
    }

    /**
     * DFS over the declared edges; each back edge into the current
     * path is one GRAPH_CYCLE error.
     *
     * @param array<string, true> $path steps on the current DFS path
     * @param array<string, true> $visited fully explored steps
     * @param ValidationMessage[] $messages
     */
    private function walk(
        Definition $definition,
        string $stepKey,
        array &$path,
        array &$visited,
        array &$messages
    ): void {
        if (isset($visited[$stepKey])) {
            return;
        }
        $path[$stepKey] = true;
        foreach ($definition->getStepEdges($stepKey) as $edge => $target) {
            if ($target === null) {
                continue;
            }
            if (isset($path[$target])) {
                $messages[] = ValidationMessage::error(
                    self::CODE_CYCLE,
                    (string) __(
                        'This step leads back to an earlier one, so the workflow would never end. '
                        . 'Connect it with a later step.'
                    ),
                    $stepKey,
                    (string) $edge
                );
                continue;
            }
            $this->walk($definition, $target, $path, $visited, $messages);
        }
        unset($path[$stepKey]);
        $visited[$stepKey] = true;
    }
}
