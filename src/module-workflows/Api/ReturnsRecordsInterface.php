<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Implemented by actions that can look up records. A loop can go through
 * "items" and actions inside the loop work on them. A step that only counts
 * matches declares just "count" through ConfiguredOutputInterface.
 *
 * @api
 */
interface ReturnsRecordsInterface extends DescribesOutputInterface
{
    /**
     * What the items are, e.g. "sales_order"
     */
    public function getRecordType(): string;

    /**
     * @return array<string, string> field of an item => merchant-facing label
     */
    public function getRecordFields(): array;
}
