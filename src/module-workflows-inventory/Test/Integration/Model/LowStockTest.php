<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Test\Integration\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsInventory\Model\Search\StockSource;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class LowStockTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testAProductWithVariantsIsNotLowOnStock(): void
    {
        $output = $this->findStock([]);
        $types = array_unique(array_column($output['items'], 'type_id'));

        $this->assertContains('simple', $types);
        $this->assertNotContains('configurable', $types);
        $this->assertCount($output['count'], $output['items']);

        $one = $this->findStock(['limit' => 1]);
        $this->assertCount(1, $one['items']);
        $this->assertSame($output['count'], $one['count'], 'It has to say how many it left out');
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testATestSaysWhenTheShopDoesNotCountAProduct(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $pool = $objectManager->get(TriggerRecordsPool::class);
        $products = $objectManager->get(ProductRepositoryInterface::class);
        $getObstacle = static fn (string $sku): string => (string) $pool->getObstacle(
            'inventory.stock_threshold_crossed',
            (int) $products->get($sku)->getId()
        );

        $this->assertStringContainsString('only its variants', $getObstacle('configurable'));
        $this->assertSame('', $getObstacle('simple_10'));

        $stock = $objectManager->get(StockRegistryInterface::class);
        $item = $stock->getStockItemBySku('simple_10')->setUseConfigManageStock(false)->setManageStock(false);
        $stock->updateStockItemBySku('simple_10', $item);
        $this->assertStringContainsString('Manage Stock', $getObstacle('simple_10'));
    }

    public function testNamesTheSourceOnlyWhereThereAreSeveral(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        if (!$objectManager->get(Manager::class)->isEnabled('Magento_Inventory')) {
            $this->markTestSkipped('This shop has no sources.');
        }
        $this->assertArrayNotHasKey('source_name', $objectManager->create(StockSource::class)->getFields());

        $resource = $objectManager->get(ResourceConnection::class);
        $resource->getConnection()->insert(
            $resource->getTableName('inventory_source'),
            ['source_code' => 'berlin', 'name' => 'Berlin', 'enabled' => 1, 'country_id' => 'DE', 'postcode' => '10115']
        );
        $this->assertArrayHasKey('source_name', $objectManager->create(StockSource::class)->getFields());
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function findStock(array $config): array
    {
        $objectManager = Bootstrap::getObjectManager();
        $result = $objectManager->get(ActionPool::class)->get('data.find_stock')->execute(
            new ExecutionContext($objectManager->create(WorkflowExecution::class), []),
            $config + ['limit' => 1000]
        );
        $this->assertSame(null, $result->getError());

        return $result->getOutput();
    }
}
