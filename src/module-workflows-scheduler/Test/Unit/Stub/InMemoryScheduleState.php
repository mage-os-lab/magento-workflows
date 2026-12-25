<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Stub;

use MageOS\WorkflowsScheduler\Model\ScheduleState;

/**
 * The state table as an array, with the same claim rule as the real UPDATE.
 */
class InMemoryScheduleState extends ScheduleState
{
    /** @var array<int, array<string, string|null>> */
    public array $rows = [];

    public function __construct()
    {
    }

    public function load(int $workflowId): array
    {
        return $this->rows[$workflowId] ?? [];
    }

    public function plan(int $workflowId, string $scheduleKey, ?\DateTimeInterface $nextRun): void
    {
        $this->rows[$workflowId] = ['schedule_key' => $scheduleKey, 'next_run_at' => $this->format($nextRun)]
            + $this->load($workflowId);
    }

    public function clear(int $workflowId): void
    {
        if (isset($this->rows[$workflowId])) {
            $this->rows[$workflowId] = ['schedule_key' => null, 'next_run_at' => null] + $this->rows[$workflowId];
        }
    }

    public function claim(
        int $workflowId,
        string $plannedRun,
        ?\DateTimeInterface $followingRun,
        \DateTimeInterface $now
    ): bool {
        if (($this->rows[$workflowId]['next_run_at'] ?? null) !== $plannedRun) {
            return false;
        }
        $this->rows[$workflowId]['next_run_at'] = $this->format($followingRun);
        $this->rows[$workflowId]['last_run_at'] = $this->format($now);
        return true;
    }

    public function saveWatermark(int $workflowId, ?string $watermark): void
    {
        $this->rows[$workflowId]['last_run_watermark'] = $watermark;
    }

    private function format(?\DateTimeInterface $time): ?string
    {
        return $time !== null ? gmdate('Y-m-d H:i:s', $time->getTimestamp()) : null;
    }
}
