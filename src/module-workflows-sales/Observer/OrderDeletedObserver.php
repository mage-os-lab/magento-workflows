<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Observer;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Api\Data\OrderInterface;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Read the ID and store while the order still exists. EventPublisher waits for the outer
 * transaction to commit, including when a shop extension deletes several orders at once.
 */
class OrderDeletedObserver implements ObserverInterface
{
    public const EVENT_NAME = 'sales.order.deleted';

    public function __construct(
        private readonly EventPublisher $publisher,
        private readonly ResourceConnection $resource
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getData('data_object');
        if (!$order instanceof OrderInterface || (int) $order->getEntityId() <= 0) {
            return;
        }

        $id = (int) $order->getEntityId();
        $this->publisher->publishSafely(self::EVENT_NAME, function () use ($id): ?array {
            $db = $this->resource->getConnection();
            if (!$db->getTransactionLevel()) {
                return null;
            }
            // A partial or stale model may have no store, the wrong store, or have been deleted
            // already. A concurrent delete must observe the committed outcome of the first one.
            $store = $db->fetchOne(
                $db->select()->from($this->resource->getTableName('sales_order'), ['store_id'])
                    ->where('entity_id = ?', $id)
                    ->forUpdate()
            );
            if ($store === false || $store === null) {
                return null;
            }
            return ['entity_id' => $id, 'store_id' => (int) $store];
        });
    }
}
