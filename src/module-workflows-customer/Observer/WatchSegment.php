<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentStart;

/**
 * Do not enumerate customers during a save. Only a change of segment, event or
 * mode starts over. Switching off also discards pending changes.
 */
class WatchSegment implements ObserverInterface
{
    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    public function execute(Observer $observer): void
    {
        $workflow = $observer->getEvent()->getData('data_object');
        if (!$workflow instanceof WorkflowInterface || !$workflow->getWorkflowId()) {
            return;
        }
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName('mageos_workflow_segment_watch');
        $id = (int) $workflow->getWorkflowId();
        $code = SegmentStart::code($workflow);
        if ($code === null) {
            $db->delete($table, ['workflow_id = ?' => $id]);
            return;
        }
        $current = $db->fetchRow($db->select()->from($table)->where('workflow_id = ?', $id));
        if ($current && $current['segment_code'] === $code && $current['event'] === $workflow->getTriggerRef()
            && (int) $current['workflow_status'] === $workflow->getStatus()
        ) {
            return;
        }
        if ($current) {
            $db->delete($table, ['watch_id = ?' => (int) $current['watch_id']]);
        }
        $db->insert($table, [
            'workflow_id' => $id,
            'segment_code' => $code,
            'event' => $workflow->getTriggerRef(),
            'workflow_status' => $workflow->getStatus(),
        ]);
    }
}
