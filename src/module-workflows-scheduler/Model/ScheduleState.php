<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Per scheduled workflow: the next planned run and which schedule it was
 * planned with. The plan is stored in advance, so a late cron still sees that
 * a run is due, and claiming it is atomic, so a run never starts twice.
 */
class ScheduleState
{
    private const TABLE = 'mageos_workflow_schedule_state';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, string|null> empty when nothing is stored
     */
    public function load(int $workflowId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()->from($this->getTable())->where('workflow_id = ?', $workflowId);

        return $connection->fetchRow($select) ?: [];
    }

    public function plan(int $workflowId, string $scheduleKey, ?\DateTimeInterface $nextRun): void
    {
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->getTable(),
            [
                'workflow_id' => $workflowId,
                'schedule_key' => $scheduleKey,
                'next_run_at' => $this->toUtc($nextRun),
            ],
            ['schedule_key', 'next_run_at']
        );
    }

    /**
     * Forget the plan of a workflow that is switched off
     */
    public function clear(int $workflowId): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['schedule_key' => null, 'next_run_at' => null],
            ['workflow_id = ?' => $workflowId]
        );
    }

    public function delete(int $workflowId): void
    {
        $this->resourceConnection->getConnection()->delete($this->getTable(), ['workflow_id = ?' => $workflowId]);
    }

    /**
     * Move on to the following run.
     *
     * @return bool false when another process was faster
     */
    public function claim(
        int $workflowId,
        string $plannedRun,
        ?\DateTimeInterface $followingRun,
        \DateTimeInterface $now
    ): bool {
        return $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['next_run_at' => $this->toUtc($followingRun), 'last_run_at' => $this->toUtc($now)],
            ['workflow_id = ?' => $workflowId, 'next_run_at = ?' => $plannedRun]
        ) === 1;
    }

    public function saveWatermark(int $workflowId, ?string $watermark): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['last_run_watermark' => $watermark],
            ['workflow_id = ?' => $workflowId]
        );
    }

    private function toUtc(?\DateTimeInterface $time): ?string
    {
        return $time !== null ? gmdate('Y-m-d H:i:s', $time->getTimestamp()) : null;
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
