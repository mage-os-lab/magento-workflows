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
 * Rules for loops: a list to go through that exists before the loop starts,
 * only steps that can run once per item, and a clear border between what is
 * inside and what comes after.
 */
class LoopCheck implements CheckInterface
{
    public const CODE_LIST_MISSING = 'LOOP_LIST_MISSING';
    public const CODE_LIST_UNAVAILABLE = 'LOOP_LIST_UNAVAILABLE';
    public const CODE_EMPTY = 'LOOP_EMPTY';
    public const CODE_STEP_FORBIDDEN = 'LOOP_STEP_FORBIDDEN';
    public const CODE_STEP_SHARED = 'LOOP_STEP_SHARED';

    private const LIST_PATTERN = '/^(?:trigger|item|steps\.(?<step>[a-zA-Z0-9_\-]+))(?:\.[a-zA-Z0-9_\-]+)+$/';

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        $messages = [];
        foreach ($definition?->getSteps() ?? [] as $stepKey => $step) {
            if (($step['type'] ?? null) === Definition::STEP_FOREACH) {
                array_push(
                    $messages,
                    ...$this->checkList($definition, (string) $stepKey, trim((string) ($step['list'] ?? ''))),
                    ...$this->checkBody($definition, (string) $stepKey)
                );
            }
        }
        return $messages;
    }

    /**
     * @return ValidationMessage[]
     */
    private function checkList(Definition $definition, string $loopKey, string $list): array
    {
        if ($list === '') {
            return [ValidationMessage::error(
                self::CODE_LIST_MISSING,
                (string) __('Choose the list this loop goes through.'),
                $loopKey
            )];
        }
        if (!preg_match(self::LIST_PATTERN, $list, $match)
            || (str_starts_with($list, 'item.') && $definition->getLoopOf($loopKey) === null)
        ) {
            return [ValidationMessage::error(
                self::CODE_LIST_UNAVAILABLE,
                (string) __('"%1" isn\'t a list, so this loop can\'t go through it. Choose another one.', $list),
                $loopKey
            )];
        }
        $source = $match['step'] ?? '';
        if ($source !== '' && !in_array($source, $definition->getStepsBefore($loopKey), true)) {
            return [ValidationMessage::error(
                self::CODE_LIST_UNAVAILABLE,
                (string) __('The list comes from a step that doesn\'t run before this loop. Choose another one.'),
                $loopKey
            )];
        }
        return [];
    }

    /**
     * @return ValidationMessage[]
     */
    private function checkBody(Definition $definition, string $loopKey): array
    {
        if (count($definition->getEnclosingLoops($loopKey)) >= 2) {
            return [ValidationMessage::error(
                self::CODE_STEP_FORBIDDEN,
                (string) __('Only two levels of loops are allowed. Move this loop out one level.'),
                $loopKey
            )];
        }
        $inside = $definition->getLoopSteps($loopKey);
        if ($inside === []) {
            return [ValidationMessage::warning(
                self::CODE_EMPTY,
                (string) __('This loop has no steps, so nothing happens for the items.'),
                $loopKey
            )];
        }

        $messages = [];
        foreach ($inside as $stepKey) {
            $type = (string) ($definition->getStep($stepKey)['type'] ?? '');
            if (!in_array($type, Definition::LOOP_STEP_TYPES, true)) {
                $messages[] = ValidationMessage::error(
                    self::CODE_STEP_FORBIDDEN,
                    (string) match ($type) {
                        Definition::STEP_APPROVAL => __(
                            'Approvals can\'t be inside a loop. Move this step before or after the loop.'
                        ),
                        default => __('A loop can\'t wait. Move this step before or after the loop.'),
                    },
                    $stepKey
                );
            }
        }
        foreach ($this->getEntrances($definition, $loopKey, $inside) as $stepKey) {
            $messages[] = ValidationMessage::error(
                self::CODE_STEP_SHARED,
                (string) __(
                    'This step is used inside and outside a loop. It runs either for each item or after the last one, '
                    . 'so separate the two paths.'
                ),
                $stepKey
            );
        }
        return $messages;
    }

    /**
     * Steps of the loop that something outside of it leads to
     *
     * @param string[] $inside
     * @return string[]
     */
    private function getEntrances(Definition $definition, string $loopKey, array $inside): array
    {
        $targets = [$definition->getEntryKey()];
        foreach (array_keys($definition->getSteps()) as $stepKey) {
            $stepKey = (string) $stepKey;
            if (!in_array($stepKey, $inside, true)) {
                $edges = $definition->getStepEdges($stepKey);
                if ($stepKey === $loopKey) {
                    unset($edges['body']);
                }
                array_push($targets, ...array_values($edges));
            }
        }
        return array_values(array_intersect($inside, array_filter($targets)));
    }
}
