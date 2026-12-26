<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsLoyalty\Test\Unit\Plugin;

use Magento\Framework\DataObject;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use MageOS\WorkflowsLoyalty\Model\PointsBalance;
use MageOS\WorkflowsLoyalty\Plugin\PointsAddedPlugin;
use MageOS\WorkflowsLoyalty\Test\Unit\Stub\FakePoints;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class PointsAddedPluginTest extends TestCase
{
    public function testOnlyNewPointsAreAnnounced(): void
    {
        $publisher = new RecordingEventPublisher();
        $customer = new class () extends DataObject {
            public function getStoreId(): int
            {
                return 2;
            }
        };
        $plugin = new PointsAddedPlugin($publisher, new FakeCustomerRepository($customer));
        $points = new FakePoints(520);
        foreach ([[120, 'earn', true], [120, 'earn', false], [30, 'return', true], [30, 'refund', true], [-5, 'adjust', true]] as [$change, $type, $isAdded]) {
            $this->assertSame($isAdded, $plugin->afterAdd($points, $isAdded, 7, $change, $type));
        }

        $this->assertSame([['event' => 'loyalty.points_added', 'data' => [
            'entity_id' => 7, 'store_id' => 2, 'points_added' => 120, 'points_before' => 400, 'points_after' => 520,
        ]]], $publisher->published);
        $this->assertSame(['loyalty_points' => 520], (new PointsBalance($points))->getAggregates(7));
    }
}
