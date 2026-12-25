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
 * Publishes sales.order.suspected_fraud when an order gets the status
 * "Suspected Fraud", which payment methods set while or after ordering.
 */
class SuspectedFraudObserver implements ObserverInterface
{
    public const EVENT_NAME = 'sales.order.suspected_fraud';

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('order');
        if (!$order instanceof Order
            || $order->getStatus() !== Order::STATUS_FRAUD
            || $order->getOrigData('status') === Order::STATUS_FRAUD
        ) {
            return;
        }
        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            'entity_id' => (int) $order->getEntityId(),
            'from_status' => (string) $order->getOrigData('status'),
            'store_id' => (int) $order->getStoreId(),
        ]);
    }
}
