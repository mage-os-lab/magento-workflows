<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * What a trigger can start with, for the test of a workflow. Needed when the
 * list of records alone isn't enough: a review comes with its stars, an invoice
 * with its number.
 *
 * @api
 */
interface TriggerRecordsInterface
{
    /**
     * The entity type the returned IDs belong to, for access checks and labels.
     */
    public function getRecordType(): string;

    /**
     * Newest first. An empty query lists the newest.
     *
     * @return array<int, array{id: int, hint: string|null, payload: array<string, mixed>|null}>
     *     id: record the workflow runs for, payload: values the event adds to it
     */
    public function search(string $query, int $limit): array;
}
