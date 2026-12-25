<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes sales.order.status_changed with the old and the new status, which
 * sales.order.updated doesn't have. A new order is sales.order.created.
 */
class OrderStatusChangeObserver implements ObserverInterface
{
    public const EVENT_NAME = 'sales.order.status_changed';

    /**
     * An order object keeps its original data when it is saved, so remember the
     * status for the next save
     *
     * @var \WeakMap<Order, string|null>
     */
    private \WeakMap $savedStatus;

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
        $this->savedStatus = new \WeakMap();
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        if (!$order instanceof Order || !$order->getEntityId()) {
            return;
        }

        $fromStatus = $this->savedStatus[$order] ?? $order->getOrigData('status');
        $toStatus = $order->getStatus();
        $this->savedStatus[$order] = $toStatus;
        if ($fromStatus === null || $fromStatus === $toStatus) {
            return;
        }

        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            // 'id' hydrates the payload via OrderRepositoryInterface::get($id)
            'id' => (int) $order->getEntityId(),
            'entity_id' => (int) $order->getEntityId(),
            'from_status' => (string) $fromStatus,
            'to_status' => (string) $toStatus,
            'store_id' => (int) $order->getStoreId(),
        ]);
    }
}
