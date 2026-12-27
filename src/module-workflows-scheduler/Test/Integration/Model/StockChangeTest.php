<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Integration\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsInventory\Model\StockChangeDetector;
use MageOS\WorkflowsScheduler\Test\Integration\_files\RecordingEventPublisher;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use PHPUnit\Framework\TestCase;

/**
 * Stock changes against the real stock index and mageos_workflow_stock_state.
 * Threshold is the default (mageos_workflows/scheduler/stock_threshold = 5).
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class StockChangeTest extends TestCase
{
    private \Magento\Framework\ObjectManagerInterface $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testEveryChangeIsPublishedOnce(): void
    {
        $publisher = $this->configureRecordingPublisher();
        $productId = (int) $this->objectManager->get(ProductRepositoryInterface::class)->get('simple')->getId();
        $resource = $this->objectManager->get(ResourceConnection::class);
        $setStock = static function (float $qty, int $isInStock) use ($resource, $productId): void {
            $resource->getConnection()->update(
                $resource->getTableName('cataloginventory_stock_status'),
                ['qty' => $qty, 'stock_status' => $isInStock],
                ['product_id = ?' => $productId]
            );
        };
        $detector = $this->objectManager->create(StockChangeDetector::class);

        $setStock(10.0, 1);
        $detector->execute();
        $this->assertSame(0, $publisher->count(), 'The first run only remembers the stock');

        $setStock(3.0, 1);
        $detector->execute();
        $detector->execute();
        $changes = $publisher->payloadsFor(StockChangeDetector::EVENT_QUANTITY_CHANGED);
        $this->assertCount(1, $changes);
        $this->assertSame($productId, $changes[0]['entity_id']);
        $this->assertSame(-7.0, $changes[0]['qty_change']);
        $this->assertCount(1, $publisher->payloadsFor(StockChangeDetector::EVENT_THRESHOLD_CROSSED));

        $setStock(0.0, 0);
        $detector->execute();
        $this->assertCount(1, $publisher->payloadsFor(StockChangeDetector::EVENT_OUT_OF_STOCK));

        $setStock(8.0, 1);
        $detector->execute();
        $detector->execute();
        $this->assertCount(1, $publisher->payloadsFor(StockChangeDetector::EVENT_BACK_IN_STOCK));
        $this->assertCount(1, $publisher->payloadsFor(StockChangeDetector::EVENT_THRESHOLD_CROSSED));
    }

    /**
     * Multi source inventory keeps ordered items in the quantity until they ship
     *
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAnOrderChangesTheQuantityBeforeItShips(): void
    {
        if (!$this->objectManager->get(ModuleManager::class)->isEnabled('Magento_InventoryReservations')) {
            $this->markTestSkipped('Needs multi source inventory');
        }
        $publisher = $this->configureRecordingPublisher();
        $detector = $this->objectManager->create(StockChangeDetector::class);
        $resource = $this->objectManager->get(ResourceConnection::class);
        $qty = (float) $resource->getConnection()->fetchOne(
            $resource->getConnection()->select()
                ->from(['stock' => $resource->getTableName('cataloginventory_stock_status')], 'qty')
                ->join(['p' => $resource->getTableName('catalog_product_entity')], 'p.entity_id = stock.product_id', [])
                ->where('p.sku = ?', 'simple')
        );
        $detector->execute();
        foreach ([-2, -1] as $reserved) {
            $resource->getConnection()->insert(
                $resource->getTableName('inventory_reservation'),
                ['stock_id' => 1, 'sku' => 'simple', 'quantity' => $reserved]
            );
        }
        $detector->execute();
        $detector->execute();

        $changes = $publisher->payloadsFor(StockChangeDetector::EVENT_QUANTITY_CHANGED);
        $this->assertCount(1, $changes);
        $this->assertSame([$qty - 3, -3.0], [$changes[0]['qty'], $changes[0]['qty_change']]);
    }

    private function configureRecordingPublisher(): RecordingEventPublisher
    {
        $this->objectManager->configure([
            'preferences' => [EventPublisher::class => RecordingEventPublisher::class],
        ]);
        /** @var RecordingEventPublisher $publisher */
        $publisher = $this->objectManager->get(EventPublisher::class);
        return $publisher;
    }
}
