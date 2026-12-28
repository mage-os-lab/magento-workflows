<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;

/**
 * Deliver at most one batch per workflow per minute. A durable membership ID
 * lets the dispatcher recognize a repeat after a crash between dispatch and
 * acknowledgement, without suppressing a later re-entry by the same customer.
 */
class DeliverChanges
{
    public const BATCH_SIZE = 200;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SegmentCatalog $segments,
        private readonly WorkflowRepositoryInterface $workflows,
        private readonly Dispatcher $dispatcher,
        private readonly WorkflowSuppression $suppression,
        private readonly Share $share
    ) {
    }

    /**
     * @param array<string, mixed> $watch
     */
    public function deliver(Segment $segment, array $watch): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(Membership::MEMBER);
        $watchId = (int) $watch['watch_id'];
        $pending = $db->fetchPairs($db->select()->from($table, ['member_id', 'customer_id'])
            ->where('watch_id = ?', $watchId)->where('pending = 1')
            ->order('member_id')->limit(self::BATCH_SIZE));
        if (!$pending) {
            return;
        }
        $workflow = $this->workflows->getById((int) $watch['workflow_id']);
        if (SegmentStart::code($workflow) !== $segment->code || $workflow->getTriggerRef() !== $watch['event']
            || $workflow->getStatus() !== (int) $watch['workflow_status']
        ) {
            return;
        }
        $website = $this->segments->websiteFor($segment);
        $store = $website->getDefaultStore();
        if (!$store || !$store->getIsActive() || !$this->dispatcher->matchesScope($workflow, ['store_id' => $store->getId()])) {
            return;
        }
        $active = array_filter($website->getStores(), static fn ($view): bool => (bool) $view->getIsActive());
        $storeIds = array_map(static fn ($view): int => (int) $view->getId(), $active);
        $websiteScope = $this->share->isWebsiteScope();
        $accounts = $this->resource->getTableName('customer_entity');
        foreach ($pending as $memberId => $customerId) {
            if ($this->suppression->isSuppressed()) {
                return;
            }
            // Deleting an account or switching off removes its row, even during a large batch.
            $current = $db->fetchRow($db->select()->from(['m' => $table], ['member_id'])
                ->joinInner(['c' => $accounts], 'c.entity_id = m.customer_id', ['website_id', 'store_id'])
                ->where('m.member_id = ?', $memberId)->where('m.watch_id = ?', $watchId)->where('m.pending = 1'));
            if (!$current) {
                continue;
            }
            $where = ['member_id = ?' => $memberId, 'watch_id = ?' => $watchId];
            // A transfer between websites is not a departure to report to the old website.
            if ($websiteScope && (int) $current['website_id'] !== $segment->websiteId) {
                $db->delete($table, $where);
                continue;
            }
            // The language of the customer. A shared account can belong to a store view of another website.
            $own = (int) $current['store_id'];
            $result = $this->dispatcher->dispatchLoaded($workflow, [
                'event_id' => 'segment:' . $memberId,
                'entity_id' => (int) $customerId,
                'customer_id' => (int) $customerId,
                'store_id' => in_array($own, $storeIds, true) ? $own : (int) $store->getId(),
            ]);
            if ($result === null && $this->suppression->isSuppressed()) {
                return;
            }
            if ($watch['event'] === SegmentStart::LEFT) {
                $db->delete($table, $where);
            } else {
                $db->update($table, ['pending' => 0], $where);
            }
        }
    }
}
