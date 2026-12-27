<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Test\Integration\Action\Data;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Module\Manager;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsInventory\Action\Data\InventoryReport;
use MageOS\WorkflowsInventory\Model\Search\StockSource;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
 */
class InventoryReportTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private ExecutionContext $context;
    private int $website;

    protected function setUp(): void
    {
        $this->context = new ExecutionContext($this->om()->create(WorkflowExecution::class), simulation: true);
        $this->website = (int) $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView()->getWebsiteId();
    }

    public function testOneProductAtTwoSourcesCountsOnceAndAnUnrelatedWarehouseIsExcluded(): void
    {
        $report = $this->om()->get(ActionPool::class)->get('data.inventory_report');
        self::assertSame('Magento_Catalog::products', $report->getAclResource());
        if (!$this->om()->get(Manager::class)->isEnabled('Magento_InventorySales')) {
            self::markTestSkipped('This shop does not map sources to websites.');
        }
        $this->db()->insert($this->table('inventory_source'), [
            'source_code' => 'east', 'name' => 'East warehouse', 'enabled' => 1,
            'country_id' => 'DE', 'postcode' => '10115',
        ]);
        $items = $this->table('inventory_source_item');
        $this->db()->insertOnDuplicate($items, [
            'sku' => 'simple_10', 'source_code' => 'default', 'quantity' => 3.125, 'status' => 1,
        ], ['quantity', 'status']);
        $this->db()->insert($items, [
            'sku' => 'simple_10', 'source_code' => 'east', 'quantity' => -1, 'status' => 0,
        ]);
        $config = ['group_by' => 'sku', 'conditions' => $this->oneProduct()];
        $this->context->setPreviewWebsites([]);
        $all = $report->execute($this->context, $config)->getOutput();
        self::assertSame(1, $all['total']);
        self::assertSame([
            'key' => 'simple_10', 'label' => 'simple_10', 'quantity' => '2.125',
            'products' => 1, 'stock_rows' => 2, 'out_of_stock' => 1, 'depleted' => 1,
        ], $all['items'][0]);
        $this->context->setPreviewWebsites([$this->website]);
        $limited = $report->simulate($this->context, $config);
        self::assertFalse($limited->isFailure(), (string) $limited->getError());
        $item = $limited->getOutput()['items'][0];
        self::assertSame(1, $item['stock_rows']);
        self::assertSame('3.125', $item['quantity']);
        self::assertSame(0, $item['out_of_stock']);
        $summary = $report->execute($this->context, [
            'report_mode' => 'query',
            'query' => "FROM inventory SHOW quantity_on_hand, products WHERE sku = 'simple_10'",
        ]);
        self::assertFalse($summary->isFailure(), (string) $summary->getError());
        self::assertSame([['quantity_on_hand' => '3.125', 'products' => 1]], $summary->getOutput()['items']);

        $this->context->setPreviewWebsites([]);
        $bySource = $report->simulate($this->context, [
            'group_by' => 'source_code', 'direction' => 'asc', 'limit' => '1',
        ] + $config)->getOutput();
        self::assertSame('east', $bySource['items'][0]['key']);
        self::assertSame('East warehouse', $bySource['items'][0]['label']);
        self::assertTrue($bySource['has_more']);
        $byStatus = $report->simulate($this->context, ['group_by' => 'is_in_stock'] + $config)->getOutput();
        self::assertSame(['1', '0'], array_column($byStatus['items'], 'key'));
        self::assertSame(['In Stock', 'Out of Stock'], array_column($byStatus['items'], 'label'));

        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(false);
        $withoutChannels = $this->om()->create(InventoryReport::class, ['modules' => $modules]);
        $this->context->setPreviewWebsites([$this->website]);
        self::assertTrue($withoutChannels->execute($this->context, $config)->isFailure());

        $this->context->setPreviewWebsites([998887]);
        $missing = $report->simulate($this->context, $config);
        self::assertTrue($missing->isFailure());
        self::assertArrayNotHasKey('items', $missing->getOutput());
    }

    public function testLegacyStockReportsOnlyQuantityBearingProductsAndRefusesSourceGrouping(): void
    {
        $modules = $this->createStub(Manager::class);
        $modules->method('isEnabled')->willReturn(false);
        $stock = $this->om()->create(StockSource::class, ['moduleManager' => $modules]);
        $report = $this->om()->create(InventoryReport::class, ['stock' => $stock, 'modules' => $modules]);
        $this->context->setPreviewWebsites([$this->website]);
        $id = (int) $this->om()->get(ProductRepositoryInterface::class)->get('simple_10')->getId();
        $this->db()->update($this->table('cataloginventory_stock_item'), [
            'qty' => 4.25, 'is_in_stock' => 0,
        ], ['product_id = ?' => $id]);
        $config = ['conditions' => $this->oneProduct()];
        $result = $report->simulate($this->context, $config);
        self::assertFalse($result->isFailure(), (string) $result->getError());
        self::assertSame('4.25', $result->getOutput()['items'][0]['quantity']);
        self::assertSame(1, $result->getOutput()['items'][0]['out_of_stock']);
        self::assertSame(0, $result->getOutput()['items'][0]['depleted']);
        $summary = $report->simulate($this->context, $config + [
            'report_mode' => 'query', 'query' => 'FROM inventory SHOW quantity, out_of_stock WHERE quantity > 4',
        ]);
        self::assertSame([['quantity' => '4.25', 'out_of_stock' => 1]], $summary->getOutput()['items']);
        $grouped = $report->simulate($this->context, $config + [
            'report_mode' => 'query', 'query' => 'FROM inventory SHOW quantity GROUP BY sku HAVING quantity > 4.20',
        ]);
        self::assertFalse($grouped->isFailure(), (string) $grouped->getError());
        self::assertSame(['simple_10'], array_column($grouped->getOutput()['items'], 'sku'));
        $types = $report->execute($this->context, ['group_by' => 'type_id'])->getOutput()['items'];
        self::assertContains('simple', array_column($types, 'key'));
        self::assertNotContains('configurable', array_column($types, 'key'));
        foreach ([
            ['report_mode' => 'query', 'query' => 'FROM inventory SHOW quantity GROUP BY source_code'],
            ['report_mode' => 'query', 'query' => 'FROM inventory SHOW quantity SINCE today'],
            ['group_by' => 'source_code'], ['sort' => 'price'], ['conditions' => 'bad'],
            ['conditions' => '{"conditions":[{"attribute":"absent","operator":"==","value":"1"}]}'],
        ] as $invalid) {
            self::assertTrue($report->simulate($this->context, $invalid)->isFailure());
        }
    }

    private function oneProduct(): string
    {
        return '{"conditions":[{"attribute":"sku","operator":"==","value":"simple_10"}]}';
    }
}
