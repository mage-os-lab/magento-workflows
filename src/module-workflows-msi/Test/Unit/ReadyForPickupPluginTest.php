<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMsi\Test\Unit;

use Magento\InventoryInStorePickupSalesApi\Api\Data\ResultExtensionInterface;
use Magento\InventoryInStorePickupSalesApi\Api\Data\ResultInterface;
use Magento\InventoryInStorePickupSalesApi\Api\NotifyOrdersAreReadyForPickupInterface;
use MageOS\WorkflowsMsi\Plugin\ReadyForPickupPlugin;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class ReadyForPickupPluginTest extends TestCase
{
    public function testOnlyOrdersThatAreReadyArePublished(): void
    {
        $publisher = new RecordingEventPublisher();
        $connection = new class {
            public function __call(string $name, array $arguments): self
            {
                return $this;
            }

            public function fetchRow(): array
            {
                return ['store_id' => '1', 'pickup_location_code' => 'berlin', 'pickup_location_name' => 'Berlin'];
            }
        };
        $result = new class implements ResultInterface {
            public function isSuccessful(): bool
            {
                return false;
            }

            public function getErrors(): array
            {
                return [['id' => 12, 'message' => 'The order is not ready for pickup']];
            }

            public function setExtensionAttributes(?ResultExtensionInterface $extensionAttributes): void
            {
            }

            public function getExtensionAttributes(): ?ResultExtensionInterface
            {
                return null;
            }
        };
        $subject = new class implements NotifyOrdersAreReadyForPickupInterface {
            public function execute(array $orderIds): ResultInterface
            {
                throw new \LogicException('Not used');
            }
        };

        $plugin = new ReadyForPickupPlugin($publisher, new FakeResourceConnection($connection));
        $this->assertSame($result, $plugin->afterExecute($subject, $result, [11, 12]));

        $this->assertSame([[
            'event' => 'sales.order.ready_for_pickup',
            'data' => [
                'entity_id' => 11,
                'store_id' => '1',
                'pickup_location_code' => 'berlin',
                'pickup_location_name' => 'Berlin',
            ],
        ]], $publisher->published);
    }
}
