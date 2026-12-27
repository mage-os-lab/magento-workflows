<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order\Status\History;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use MageOS\WorkflowsTriggersCore\Service\FirstSave;

/**
 * Publishes sales.order.comment_added, with the order as its record.
 *
 * Magento also stores a comment without a text for a new status. That's
 * sales.order.status_changed and doesn't count here. Neither does the one about a decision:
 * it has a note only the team may read.
 */
class OrderCommentAddedObserver implements ObserverInterface
{
    public const EVENT_NAME = 'sales.order.comment_added';

    /** Set on a comment that starts no workflow */
    public const IS_INTERNAL = 'is_workflow_internal';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly FirstSave $firstSave
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $history = $observer->getEvent()->getData('data_object');
        if (!$history instanceof History || $history->getData(self::IS_INTERNAL)) {
            return;
        }

        // Without the marker the order.add_comment action leaves in its comments
        $comment = trim((string)preg_replace('/<!--.*?-->/s', '', (string)$history->getComment()));
        if ($comment === '') {
            // Status-only history row: covered by sales.order.status_changed.
            return;
        }

        $orderId = (int)$history->getParentId();
        if ($orderId <= 0 || !$this->firstSave->isFirst($history)) {
            return;
        }

        /** @var \Magento\Sales\Model\Order|null $order */
        $order = $history->getOrder();

        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            // 'id' hydrates the parent order via OrderRepositoryInterface::get($id)
            'id' => $orderId,
            'entity_id' => $orderId,
            'order_id' => $orderId,
            'comment_id' => (int)$history->getEntityId(),
            'comment' => $comment,
            'status' => (string)$history->getStatus(),
            'is_customer_notified' => (bool)$history->getIsCustomerNotified(),
            'is_visible_on_front' => (bool)$history->getIsVisibleOnFront(),
            'store_id' => (int)$order?->getStoreId(),
        ]);
    }
}
