<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Finds the records of one entity type by what a merchant knows about them:
 * order number, email, name, SKU. Registered in the EntityLookupPool.
 *
 * @api
 */
interface EntityLookupInterface
{
    /**
     * Matching records, newest first. An empty query lists the newest.
     *
     * @return array<int, array{id: int, label: string}>
     */
    public function search(string $query, int $limit): array;

    /**
     * IDs of all records whose runs should show up in a search, newest first
     *
     * @return int[]
     */
    public function findIds(string $query, int $limit): array;

    /**
     * @param int[] $ids
     * @return array<int, string> ID => label; missing records are left out
     */
    public function getLabels(array $ids): array;
}
