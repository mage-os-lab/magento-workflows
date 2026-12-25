<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Editor\AdminNumbers;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Rule\Operators;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Conditions that can never match because something is missing: the value, or
 * a number where the field has one. Such a workflow can be saved as a draft,
 * but not go live. A choice this shop doesn't have, such as "Germany" instead
 * of "DE" or a status of another shop, is only worth a warning.
 */
class ConditionValuesCheck implements CheckInterface
{
    public const CODE_CONDITION_UNFINISHED = 'CONDITION_UNFINISHED';
    public const CODE_VALUE_UNKNOWN = 'CONDITION_VALUE_UNKNOWN';

    private const DATE = '/^(\d{4}-\d{2}-\d{2}.*|[+-]\s*\d+\s+(minute|hour|day|week|month|year)s?)$/i';

    public function __construct(
        private readonly ConditionMetaProvider $conditionMeta,
        private readonly ConditionTypeResolver $typeResolver,
        private readonly AdminNumbers $numbers
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $entityType = (string) $subject->getEntityType();
        if (!$subject->isEnabled() || $entityType === '') {
            return [];
        }
        $messages = $this->checkTree($entityType, $subject->getConditionsSerialized());
        // The raw one: an unfinished definition often can't be parsed
        $definition = json_decode($subject->getDefinitionJson(), true);
        foreach (is_array($definition['steps'] ?? null) ? $definition['steps'] : [] as $stepKey => $step) {
            $trees = match ($step['type'] ?? null) {
                Definition::STEP_BRANCH => [[null, $step['conditions_serialized'] ?? null]],
                Definition::STEP_SWITCH => array_map(
                    static fn (mixed $case): array => [
                        'case:' . ($case['key'] ?? ''),
                        $case['conditions_serialized'] ?? null,
                    ],
                    (array) ($step['cases'] ?? [])
                ),
                default => [],
            };
            foreach ($trees as [$edge, $tree]) {
                array_push($messages, ...$this->checkTree($entityType, $tree, (string) $stepKey, $edge));
            }
        }
        return $messages;
    }

    /**
     * @return ValidationMessage[]
     */
    private function checkTree(
        string $entityType,
        mixed $serialized,
        ?string $stepKey = null,
        ?string $edge = null
    ): array {
        $tree = is_string($serialized) ? json_decode($serialized, true) : null;
        $messages = [];
        foreach (is_array($tree)
            ? array_unique($this->findProblems($entityType, $this->typeResolver->normalizeTree($tree)), SORT_REGULAR)
            : [] as [$code, $problem]
        ) {
            $messages[] = $code === self::CODE_VALUE_UNKNOWN
                ? ValidationMessage::warning($code, $problem, $stepKey, $edge)
                : ValidationMessage::error($code, $problem, $stepKey, $edge);
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<int, array{string, string}> code and text
     */
    private function findProblems(string $entityType, array $node): array
    {
        if (isset($node['conditions'])) {
            $problems = ($node['relation'] ?? null) === ''
                ? [[self::CODE_CONDITION_UNFINISHED, (string) __('Choose which related record to check.')]]
                : [];
            foreach (array_filter((array) $node['conditions'], 'is_array') as $child) {
                array_push($problems, ...$this->findProblems($entityType, $child));
            }
            return $problems;
        }
        if (($node['attribute'] ?? null) === '') {
            return [[
                self::CODE_CONDITION_UNFINISHED,
                (string) __('A condition doesn\'t say what to check. Choose a field, or remove it.'),
            ]];
        }
        $condition = $this->conditionMeta->describe($entityType, $node);
        if ($condition === null) {
            return [];
        }
        $problem = $this->getProblem($condition, $node);
        if ($problem !== null) {
            return [[self::CODE_CONDITION_UNFINISHED, $problem]];
        }
        return array_map(static fn (string $value): array => [self::CODE_VALUE_UNKNOWN, (string) __(
            'The condition "%1" uses "%2", which this shop doesn\'t have in its list. Choose the value again.',
            $condition['label'],
            $value
        )], $this->findUnknownValues($condition['choices'] ?? [], $node));
    }

    /**
     * @param string[] $choices
     * @param array<string, mixed> $node
     * @return string[]
     */
    private function findUnknownValues(array $choices, array $node): array
    {
        $operator = (string) ($node['operator'] ?? '');
        $value = $node['value'] ?? null;
        if ($choices === [] || !Operators::needsValue($operator)) {
            return [];
        }
        $values = is_string($value) && in_array($operator, ['()', '!()'], true) ? explode(',', $value) : (array) $value;
        $values = array_map(static fn (mixed $one): string => is_scalar($one) ? trim((string) $one) : '', $values);

        return array_values(array_filter(
            array_diff($values, $choices),
            static fn (string $one): bool => $one !== '' && !str_contains($one, '{{')
        ));
    }

    /**
     * @param array{label: string, input_type: string} $condition
     * @param array<string, mixed> $node
     */
    private function getProblem(array $condition, array $node): ?string
    {
        $isUnfinished = Operators::isUnfinished($node);
        $value = $node['value'] ?? null;
        if (!$isUnfinished && (!is_string($value) || is_numeric($value) || str_contains($value, '{{')
            || !Operators::needsValue((string) ($node['operator'] ?? '')))
        ) {
            return null;
        }
        if ($isUnfinished) {
            return (string) __(
                'The condition "%1" has no value. Fill it in. If you mean records without a value, choose "is empty".',
                $condition['label']
            );
        }
        $isList = in_array($node['operator'] ?? '', ['()', '!()'], true);
        $isDate = preg_match(self::DATE, trim($value)) === 1;
        $isSize = in_array($node['operator'] ?? '', ['>', '<', '>=', '<='], true);
        return match (true) {
            // "Any other value" can be a number or a date
            ($condition['input_type'] === 'numeric' && !$isList)
                || ($condition['input_type'] === 'string' && $isSize && !$isDate)
                => (string) __(
                    'The condition "%1" needs a number like 1000 or %2, not "%3".',
                    $condition['label'],
                    $this->numbers->getExample(),
                    $value
                ),
            $condition['input_type'] === 'date' && !$isDate => (string) __(
                'The condition "%1" needs a date like 2026-12-24 or "-30 days", not "%2".',
                $condition['label'],
                $value
            ),
            default => null,
        };
    }
}
