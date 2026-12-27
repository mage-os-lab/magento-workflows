<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

/**
 * What the run of a digest knows about its records (docs/04-definition-format.md):
 *
 *   trigger = {batch:true, count, window:{from,to}, overflow, items:[...]}
 *
 * `count` is the number of all matches. `items` never has more than the cap, and
 * `overflow` says that some are missing.
 */
class BatchContextBuilder
{
    /**
     * @param array<int, array<string, mixed>> $cappedItems already capped to item_cap
     * @param array{from?: ?string, to?: ?string} $window
     * @return array<string, mixed>
     */
    public function build(int $count, array $cappedItems, array $window, int $itemCap): array
    {
        return [
            'batch' => true,
            'count' => $count,
            'overflow' => $count > $itemCap,
            'window' => [
                'from' => $window['from'] ?? null,
                'to' => $window['to'] ?? null,
            ],
            'items' => array_values($cappedItems),
        ];
    }
}
