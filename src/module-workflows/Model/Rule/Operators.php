<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

use MageOS\Workflows\Model\Rule\Condition\RelatedEntity\Combine as RelatedRecord;
use MageOS\Workflows\Model\Variable\ReadableValue;

/**
 * The comparisons of all conditions, with one set of words.
 */
class Operators
{
    public const IS_EMPTY = 'empty';
    public const NOT_EMPTY = '!empty';

    /** "Is undefined" of Magento's own rules, the same as "is empty" */
    private const UNDEFINED = '<=>';

    /**
     * Dates and lists of names have some words of their own
     *
     * @return array<string, \Magento\Framework\Phrase>
     */
    public static function getLabels(string $inputType = ''): array
    {
        $own = match ($inputType) {
            'date' => [
                '>' => __('is after'),
                '<' => __('is before'),
                '>=' => __('is on or after'),
                '<=' => __('is on or before'),
            ],
            NameList::INPUT_TYPE => NameList::getOperators(),
            default => [],
        };
        return $own + [
            '==' => __('is'),
            '!=' => __('is not'),
            '>' => __('is more than'),
            '<' => __('is less than'),
            '>=' => __('is at least'),
            '<=' => __('is at most'),
            '{}' => __('contains'),
            '!{}' => __('does not contain'),
            '()' => __('is one of'),
            '!()' => __('is not one of'),
            self::IS_EMPTY => __('is empty'),
            self::NOT_EMPTY => __('is not empty'),
        ];
    }

    /**
     * The comparisons that make sense for a kind of field. A stored condition can use others.
     *
     * @return array<string, string[]>
     */
    public static function getByInputType(): array
    {
        $isEmpty = [self::IS_EMPTY, self::NOT_EMPTY];
        $size = ['==', '!=', '>', '<', '>=', '<='];

        return [
            'string' => ['==', '!=', '{}', '!{}', '()', '!()', ...$isEmpty],
            'numeric' => [...$size, '()', '!()', ...$isEmpty],
            'date' => [...$size, ...$isEmpty],
            'select' => ['==', '!=', '()', '!()', ...$isEmpty],
            'boolean' => ['==', '!='],
            'multiselect' => ['()', '!()', ...$isEmpty],
            NameList::INPUT_TYPE => [...array_keys(NameList::getOperators()), ...$isEmpty],
        ];
    }

    /**
     * The same for the kinds of ReadableValue, with their words
     *
     * @return array<string, array<string, \Magento\Framework\Phrase>>
     */
    public static function getByKind(): array
    {
        $kinds = array_map(static fn (string $type): array => self::getWords($type, self::getByInputType()[$type]), [
            ReadableValue::TEXT => 'string',
            ReadableValue::LINK => 'string',
            ReadableValue::NUMBER => 'numeric',
            ReadableValue::MONEY => 'numeric',
            ReadableValue::DATE => 'date',
            ReadableValue::TIME => 'date',
            ReadableValue::YES_NO => 'boolean',
            ReadableValue::CHOICE => 'select',
            ReadableValue::COUNTRY => 'select',
        ]);
        return $kinds + ['list' => self::getWords('', ['{}', '!{}', self::IS_EMPTY, self::NOT_EMPTY])];
    }

    /**
     * @param string[] $operators
     * @return array<string, \Magento\Framework\Phrase>
     */
    public static function getWords(string $inputType, array $operators): array
    {
        $labels = self::getLabels($inputType);
        return array_combine($operators, array_map(static fn (string $operator) => $labels[$operator], $operators));
    }

    public static function needsValue(string $operator): bool
    {
        return !in_array($operator, [self::IS_EMPTY, self::NOT_EMPTY, self::UNDEFINED], true);
    }

    /**
     * Whether a condition compares with nothing. Zero is a value.
     */
    public static function isMissing(mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, static fn (mixed $one): bool => !self::isMissing($one)) === [];
        }
        return $value === null || $value === false || (is_string($value) && trim($value) === '');
    }

    /**
     * A stored condition that needs a value and has none
     *
     * @param array<string, mixed> $node
     */
    public static function isUnfinished(array $node): bool
    {
        return isset($node['attribute']) && !isset($node['conditions'])
            && self::needsValue(is_string($node['operator'] ?? null) ? $node['operator'] : '')
            && self::isMissing($node['value'] ?? null);
    }

    /**
     * An unfinished condition never matches. A group like "none of these applies" would turn that
     * around, so such a tree can't match at all.
     *
     * @param array<string, mixed> $node
     */
    public static function isUnfinishedExclusion(array $node, bool $isExclusion = false): bool
    {
        if (!isset($node['conditions'])) {
            return $isExclusion && self::isUnfinished($node);
        }
        $isExclusion = $isExclusion || (isset($node['value']) && !$node['value'])
            || ($node['match_mode'] ?? null) === RelatedRecord::MATCH_NONE;
        foreach ((array) $node['conditions'] as $child) {
            if (is_array($child) && self::isUnfinishedExclusion($child, $isExclusion)) {
                return true;
            }
        }
        return false;
    }
}
