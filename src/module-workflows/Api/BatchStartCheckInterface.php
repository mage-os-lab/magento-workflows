<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\Workflows\Api;

/**
 * Check one page of records together when explaining why a trigger cannot start.
 *
 * @api
 */
interface BatchStartCheckInterface extends ChecksStartInterface
{
    /**
     * Return the same reasons as getObstacle(), omitting records without one.
     *
     * @param int[] $entityIds IDs from one authorized page of search results
     * @return array<int, string> Reason by record ID
     */
    public function getObstacles(array $entityIds): array;
}
