<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use Magento\Rule\Model\Condition\AbstractCondition;
use Magento\Rule\Model\Condition\Combine;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCombine;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Rule\Condition\RelatedEntity\Combine as RelatedCombine;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\ValueReader;

/**
 * Tells which value each condition of an evaluated tree found, in words.
 */
class ConditionReport
{
    private const MAX_LENGTH = 200;

    /**
     * One entry per condition. "path" is its position in the serialized tree:
     * "1.0" is the first child of the second condition. "actual" is null when
     * there was nothing to compare with.
     *
     * Conditions stop at the first one that decides. $checkAll looks at the others
     * as well, which can take many queries. Without it, "checked" is false for them.
     * One that failed in a group where another was enough has "group_matched".
     *
     * "record" is the type of a related record the value comes from: see RunAccess.
     *
     * @param ValueReader|null $reader writes prices, dates and choices as people know them
     * @return array<int, array{path: string, label: string, operator: string, expected: string, actual: ?string,
     *     matched: bool, checked: bool, group_matched?: true, record?: string}>
     */
    public static function fromTree(
        Combine $combine,
        string $prefix = '',
        bool $checkAll = true,
        ?ValueReader $reader = null
    ): array {
        $checks = [];
        $model = $combine instanceof AbstractWorkflowCombine ? $combine->getCheckedModel() : null;
        foreach (array_values((array) $combine->getConditions()) as $index => $condition) {
            $path = $prefix . $index;
            if (($condition instanceof AbstractWorkflowCondition || $condition instanceof AbstractWorkflowCombine)
                && !$condition->wasChecked() && $checkAll && $model !== null
            ) {
                $condition->validate($model);
            }
            if ($condition instanceof AbstractWorkflowCondition) {
                $checks[] = self::describe($condition, $path, $reader);
                continue;
            }
            if ($condition instanceof AbstractWorkflowCombine && $condition->getCheckLabel() !== null) {
                $checks[] = [
                    'path' => $path,
                    'label' => $condition->getCheckLabel(),
                    'operator' => mb_strtolower(self::text($condition->getValueName())),
                    'expected' => '',
                    'actual' => null,
                    'matched' => (bool) $condition->getCheckResult(),
                    'checked' => $condition->wasChecked(),
                ];
            }
            if ($condition instanceof Combine) {
                $inside = self::fromTree($condition, $path . '.', $checkAll, $reader);
                if ($condition instanceof AbstractWorkflowCombine && $condition->getCheckResult()) {
                    $inside = array_map(
                        static fn (array $check): array => $check + ($check['matched'] ? [] : ['group_matched' => true]),
                        $inside
                    );
                }
                $related = $condition instanceof RelatedCombine ? $condition->getRelatedType() : null;
                array_push($checks, ...($related === null ? $inside : array_map(
                    static fn (array $check): array => $check + ['record' => $related],
                    $inside
                )));
            }
        }
        return $checks;
    }

    /**
     * @return array{path: string, label: string, operator: string, expected: string, actual: ?string, matched: bool,
     *     checked: bool}
     */
    private static function describe(
        AbstractWorkflowCondition $condition,
        string $path,
        ?ValueReader $reader
    ): array {
        $labels = self::optionLabels($condition);
        $field = ($condition instanceof CompareValue ? '' : 'trigger.') . $condition->getAttribute();
        // Items of an order and related records have fields of their own, but the same names mean the same
        $write = static fn (string $value): string => $reader?->read($field, $value) ?? self::text($value);
        $operator = (string) $condition->getOperator();
        $kind = $reader?->getKind($field, $condition->getFoundValues()[0] ?? null);
        $isDate = in_array($kind, [ReadableValue::DATE, ReadableValue::TIME], true);
        $expected = '';
        if (Operators::needsValue($operator)) {
            $value = $condition->getExpected();
            $value = $isDate ? $condition->readRelativeDate($value) : $value;
            $expected = self::text(self::names($value, $labels, $write));
            $expected = $expected === '' ? (string) __('nothing') : $expected; // 0 is something
            $valueName = (string) $condition->getData(AbstractWorkflowCondition::KEY_VALUE_NAME);
            $expected .= $valueName !== '' ? ' (' . $valueName . ')' : '';
        }
        $found = [];
        foreach ($condition->getFoundValues() as $value) {
            array_push($found, ...self::names($value, $labels, $write));
        }
        $note = $condition->getFoundNote();
        $actual = $found === [] ? $note : self::text(array_unique($found)) . ($note === '' ? '' : ', ' . $note);

        return [
            'path' => $path,
            // A field that doesn't exist any more has no label
            'label' => self::text($condition->getAttributeName())
                ?: ucfirst(str_replace('_', ' ', (string) $condition->getAttribute())),
            'operator' => self::text(($isDate ? Operators::getLabels('date')[$operator] ?? null : null)
                ?? $condition->getOperatorName()),
            'expected' => $expected,
            'actual' => $actual === '' ? null : $actual,
            'matched' => $condition->isMatched(),
            'checked' => $condition->wasChecked(),
        ];
    }

    /**
     * @param array<string, string> $labels
     * @param \Closure(string): string $write
     * @return string[] what people call the values, without empty ones
     */
    private static function names(mixed $values, array $labels, \Closure $write): array
    {
        // A choice of several can be stored as "1,4"
        $values = $labels !== [] && is_string($values) && !isset($labels[$values]) ? explode(',', $values) : (array) $values;
        $names = [];
        foreach ($values as $value) {
            if (is_scalar($value) && $value !== '') {
                $names[] = $labels[trim((string) $value)] ?? (is_bool($value) ? self::text($value) : $write((string) $value));
            }
        }
        return $names;
    }

    /**
     * @return array<string, string> value => label
     */
    private static function optionLabels(AbstractCondition $condition): array
    {
        if (!in_array($condition->getValueElementType(), ['select', 'multiselect'], true)) {
            return [];
        }
        $options = ConditionMetaProvider::getChoices($condition);

        return array_filter(array_column($options, 'label', 'value'), static fn (string $label): bool => $label !== '');
    }

    private static function text(mixed $value): string
    {
        if (is_array($value)) {
            return mb_strimwidth(implode(', ', array_map([self::class, 'text'], $value)), 0, self::MAX_LENGTH, '…');
        }
        if (is_bool($value)) {
            return (string) ($value ? __('Yes') : __('No'));
        }
        // Prices come from the database with four decimals
        return mb_strimwidth((string) preg_replace('/^(-?\d+\.\d\d)00$/', '$1', (string) $value), 0, self::MAX_LENGTH, '…');
    }
}
