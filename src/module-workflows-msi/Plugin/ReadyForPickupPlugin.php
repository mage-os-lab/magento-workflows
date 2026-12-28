<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMsi\Plugin;

use Magento\Framework\App\ResourceConnection;
use Magento\InventoryInStorePickupSalesApi\Api\Data\ResultInterface;
use Magento\InventoryInStorePickupSalesApi\Api\NotifyOrdersAreReadyForPickupInterface;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes sales.order.ready_for_pickup when the customer is told that the
 * order can be picked up.
 */
class ReadyForPickupPlugin
{
    public const EVENT_NAME = 'sales.order.ready_for_pickup';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int[] $orderIds
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function afterExecute(
        NotifyOrdersAreReadyForPickupInterface $subject,
        ResultInterface $result,
        array $orderIds
    ): ResultInterface {
        $failed = array_column($result->getErrors(), 'id');
        foreach (array_diff($orderIds, $failed) as $orderId) {
            $this->eventPublisher->publishSafely(
                self::EVENT_NAME,
                fn (): array => ['entity_id' => (int) $orderId] + $this->getPickupData((int) $orderId)
            );
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function getPickupData(int $orderId): array
    {
        $connection = $this->resourceConnection->getConnection();
        return $connection->fetchRow(
            $connection->select()
                ->from(['orders' => $this->resourceConnection->getTableName('sales_order')], ['store_id'])
                ->joinLeft(
                    ['pickup' => $this->resourceConnection->getTableName('inventory_pickup_location_order')],
                    'pickup.order_id = orders.entity_id',
                    ['pickup_location_code']
                )
                ->joinLeft(
                    ['source' => $this->resourceConnection->getTableName('inventory_source')],
                    'source.source_code = pickup.pickup_location_code',
                    ['pickup_location_name' => 'name']
                )
                ->where('orders.entity_id = ?', $orderId)
        ) ?: [];
    }
}
