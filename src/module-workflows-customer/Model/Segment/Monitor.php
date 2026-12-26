<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Lock\LockManagerInterface;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use Psr\Log\LoggerInterface;

/**
 * Check every five minutes. Between checks, drain large batches without
 * recomputing the segment. An unused installation reads only the watch table.
 */
class Monitor
{
    private const INTERVAL = 300;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SegmentCatalog $segments,
        private readonly Membership $membership,
        private readonly DeliverChanges $delivery,
        private readonly LockManagerInterface $locks,
        private readonly WorkflowSuppression $suppression,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $this->runAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    public function runAt(\DateTimeImmutable $at): void
    {
        $db = $this->resource->getConnection();
        $pending = $db->select()->from(['m' => $this->resource->getTableName(Membership::MEMBER)], ['member_id'])
            ->where('m.watch_id = w.watch_id')->where('m.pending = 1');
        // Cron starts a few seconds earlier or later from minute to minute. Keep the five-minute cadence.
        $cutoff = gmdate('Y-m-d H:i:59', $at->getTimestamp() - self::INTERVAL);
        $watches = $db->fetchAll($db->select()->from(['w' => $this->resource->getTableName(Membership::WATCH)])
            ->where('w.checked_at IS NULL OR w.checked_at <= ?', $cutoff)
            ->orWhere('EXISTS (' . $pending . ')')->order('w.watch_id'));
        if (!$watches || $this->suppression->isSuppressed()) {
            return;
        }
        $groups = [];
        foreach ($watches as $watch) {
            $groups[$watch['segment_code']][] = $watch;
        }
        foreach ($groups as $code => $group) {
            $lock = 'workflow_segment_' . $code;
            if (!$this->locks->lock($lock, 0)) {
                continue;
            }
            try {
                $segment = $this->segments->get($code);
                $due = [];
                foreach ($group as $row) {
                    if ($row['checked_at'] === null || $row['checked_at'] <= $cutoff) {
                        $due[] = (int) $row['watch_id'];
                    }
                }
                $this->membership->refresh($segment, $due, $at);
                foreach ($group as $row) {
                    try {
                        $this->delivery->deliver($segment, $row);
                    } catch (\Throwable $error) {
                        $this->logger->error('Could not deliver a workflow segment change.', [
                            'workflow_id' => (int) $row['workflow_id'], 'type' => get_class($error),
                        ]);
                    }
                }
            } catch (\Throwable $error) {
                $this->logger->error('Could not check a workflow segment.', [
                    'workflow_ids' => array_column($group, 'workflow_id'), 'type' => get_class($error),
                ]);
            } finally {
                $this->locks->unlock($lock);
            }
        }
    }
}
