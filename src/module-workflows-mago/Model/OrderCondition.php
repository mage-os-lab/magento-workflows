<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsMago\Model;

/**
 * Only name a threshold when it is a single, positive group with an unambiguous amount.
 */
class OrderCondition
{
    private const ORDER = 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\';

    /**
     * All other conditions stay generic. In particular, never repeat customer attributes.
     */
    public static function describe(string $json): ?string
    {
        $root = json_decode($json, true);
        $children = $root['conditions'] ?? null;
        if (($root['type'] ?? '') !== self::ORDER . 'Combine'
            || !in_array($root['value'] ?? null, [1, '1', true], true)
            || !in_array($root['aggregator'] ?? '', ['all', 'any'], true)
            || !is_array($children) || count($children) !== 1
        ) {
            return null;
        }
        $test = reset($children);
        $value = $test['value'] ?? null;
        if (($test['type'] ?? '') !== self::ORDER . 'Attribute' || isset($test['conditions'])
            || !(is_string($value) || is_int($value) || is_float($value))
            || !preg_match('/\A[0-9]{1,12}(?:\.[0-9]{1,4})?\z/', (string) $value)
        ) {
            return null;
        }
        $field = match ($test['attribute'] ?? null) {
            'grand_total' => __('the order total'),
            'base_grand_total' => __('the order total in base currency'),
            'subtotal' => __('the subtotal'),
            'base_subtotal' => __('the subtotal in base currency'),
            default => null,
        };
        if ($field === null) {
            return null;
        }

        return match ($test['operator'] ?? null) {
            '>' => (string) __('If %1 is over %2', $field, $value),
            '>=' => (string) __('If %1 is at least %2', $field, $value),
            '<' => (string) __('If %1 is under %2', $field, $value),
            '<=' => (string) __('If %1 is at most %2', $field, $value),
            '==' => (string) __('If %1 equals %2', $field, $value),
            '!=' => (string) __('If %1 differs from %2', $field, $value),
            default => null,
        };
    }
}
