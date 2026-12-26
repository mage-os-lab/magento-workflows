<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Test\Integration\Model\Search;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\WorkflowsSales\Model\Search\OrderSource;
use PHPUnit\Framework\TestCase;

/**
 * An order can still be processing after its first shipment.
 *
 * @magentoDbIsolation enabled
 */
class OrderSourceTest extends TestCase
{
    public function testFindsOnlyPhysicalOrdersStillWaitingForTheirFirstShipment(): void
    {
        $manager = Bootstrap::getObjectManager();
        $source = $manager->get(OrderSource::class);
        $search = $manager->get(RecordSearch::class);
        $resource = $manager->get(ResourceConnection::class);
        $db = $resource->getConnection($source->getConnectionName());
        foreach ([
            'open' => ['processing', 0, 0],
            'pending' => ['new', 0, 0],
            'partial' => ['processing', 0, 1],
            'split' => ['processing', 0, 2],
            'digital' => ['processing', 1, 0],
            'canceled' => ['canceled', 0, 0],
            'closed' => ['closed', 0, 0],
            'complete' => ['complete', 0, 0],
        ] as $number => [$state, $virtual, $shipments]) {
            $db->insert($resource->getTableName('sales_order', 'sales'), [
                'increment_id' => 'WFS-' . $number,
                'state' => $state,
                'status' => 'custom_status',
                'is_virtual' => $virtual,
            ]);
            $id = $db->lastInsertId();
            for ($i = 0; $i < $shipments; $i++) {
                $db->insert($resource->getTableName('sales_shipment', 'sales'), ['order_id' => $id]);
            }
        }

        $waiting = $this->conditions('1');
        $found = $search->find($source, $waiting, 'increment_id', false);
        self::assertSame(['WFS-open', 'WFS-pending'], array_column($found, 'increment_id'));
        self::assertArrayNotHasKey('awaiting_first_shipment', $found[0]);
        self::assertSame(2, $search->count($source, $waiting));
        self::assertSame(6, $search->count($source, $this->conditions('0')));
        self::assertSame(8, $search->count($source, $this->conditions()));
        self::assertStringNotContainsString('sales_shipment', (string) $search->createSelect($source, $this->conditions()));
    }

    private function conditions(?string $waiting = null): string
    {
        $filters = [['attribute' => 'increment_id', 'operator' => '{}', 'value' => 'WFS-']];
        if ($waiting !== null) {
            $filters[] = ['attribute' => 'awaiting_first_shipment', 'operator' => '==', 'value' => $waiting];
        }
        return (string) json_encode(['conditions' => $filters]);
    }
}
