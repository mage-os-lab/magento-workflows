<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

/**
 * The entries of a list as a merchant counts them, for loops, {% for %},
 * "Count" and "Sum".
 */
class ItemList
{
    /**
     * Magento stores a configurable product or a bundle as one row for what
     * the customer bought and further rows for the products behind it. Going
     * through all of them would do everything twice, so only the first counts.
     *
     * @return array<int, mixed>|null null when the value isn't a list
     */
    public static function from(mixed $value): ?array
    {
        if (!is_array($value) || array_filter(array_keys($value), 'is_string') !== []) {
            return null;
        }
        $ids = [];
        foreach (array_filter(array_column($value, 'item_id'), 'is_scalar') as $id) {
            $ids[(string) $id] = true;
        }
        return array_values(array_filter($value, static function (mixed $entry) use ($ids): bool {
            $parent = is_array($entry) ? $entry['parent_item_id'] ?? null : null;
            return !is_scalar($parent) || !isset($ids[(string) $parent]);
        }));
    }
}
