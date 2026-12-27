<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

/**
 * Stores the batches of digests. The seam that
 * keeps the accumulation/flush *logic* (dedupe, atomic claim, write-before-
 * publish idempotency) testable without a database. The production adapter
 * (BatchStore) implements it over ResourceConnection with insertOnDuplicate
 * and conditional UPDATEs; unit tests use an in-memory fake.
 *
 * A batch row is `{batch_id, workflow_id, window_key, status(open|flushing|
 * flushed), item_count, store_id, execution_id, flush_due_at, …}`.
 */
interface BatchStoreInterface
{
    /**
     * Ensure a batch row for (workflow_id, window_key) exists and return its
     * id. Idempotent via UNIQUE(workflow_id, window_key): concurrent openers
     * converge on one row (insertOnDuplicate, mirroring BirthdayDetector
     * — NOT the dispatcher's insert-and-catch debounce idiom).
     */
    public function openBatch(int $workflowId, string $windowKey, string $flushDueAt, int $storeId): int;

    /**
     * The workflow's oldest open batch (status=open), if any — used by the
     * interval policy so events within a window append to the same batch
     * rather than minting a new window_key each time.
     *
     * @return array<string, mixed>|null
     */
    public function findOpenBatch(int $workflowId): ?array;

    /**
     * Add a record, or replace what is known about it: it's in a batch only once
     *
     * @return bool false when the batch is no longer open. Whoever sends it has read its records already
     */
    public function upsertItem(int $batchId, int $entityId, string $snapshotJson): bool;

    /**
     * Count the records and remember the result. Not for every event: the count
     * takes longer the more there are.
     */
    public function syncItemCount(int $batchId): int;

    /**
     * Atomically claim due-and-open batches for flushing (status open→flushing,
     * conditional UPDATE — the same claim idiom as resumeWaiting). Only one
     * caller wins each row.
     *
     * @return array<int, array<string, mixed>> the rows this caller claimed
     */
    public function claimDueForFlush(string $now): array;

    /**
     * Re-claim batches stuck in `flushing` past the grace cutoff (a sweeper
     * crashed mid-flush). These may already carry a recorded execution_id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function reclaimStaleFlushing(string $cutoff): array;

    /**
     * Record the flush execution id on the batch row BEFORE publishing
     * (write-before-publish): a retry that finds it re-publishes rather than
     * creating a second execution.
     */
    public function recordExecution(int $batchId, int $executionId): void;

    /**
     * Stamp the batch flushed (after a successful publish).
     */
    public function markFlushed(int $batchId): void;

    /**
     * Return an under-minimum interval batch to `open` with a bumped
     * flush_due_at so its items carry into the next window.
     */
    public function carryOver(int $batchId, string $newFlushDueAt): void;

    /**
     * Load up to $cap item snapshots (decoded), ordered by entity id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function loadItems(int $batchId, int $cap): array;
}
