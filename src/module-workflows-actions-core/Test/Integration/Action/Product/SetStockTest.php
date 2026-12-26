<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Product;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\App\ResourceConnection;
use MageOS\WorkflowsInventory\Action\Product\SetStock;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class SetStockTest extends ProductActionTestCase
{
    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testTheStatusChangesWithoutTouchingTheCurrentQuantity(): void
    {
        $productId = (int)$this->resolve(ProductRepositoryInterface::class)->get('simple')->getId();
        $ctx = $this->buildContext($productId);
        $action = $this->resolve(SetStock::class);

        $this->assertSame(7.0, $action->execute($ctx, ['qty' => '7'])->getOutput()['qty']);
        // sold by another process after this one read the stock
        $resource = $this->resolve(ResourceConnection::class);
        foreach (['cataloginventory_stock_item' => 'product_id', 'inventory_source_item' => 'sku'] as $table => $key) {
            if ($resource->getConnection()->isTableExists($resource->getTableName($table))) {
                $resource->getConnection()->update(
                    $resource->getTableName($table),
                    [$key === 'sku' ? 'quantity' : 'qty' => 3],
                    [$key . ' = ?' => $key === 'sku' ? 'simple' : $productId]
                );
            }
        }
        $result = $action->execute($ctx, ['is_in_stock' => '0']);

        $this->assertTrue($result->isSuccess(), (string)$result->getError());
        $item = $this->resolve(StockRegistryInterface::class)->getStockItem($productId);
        $this->assertEquals(3, $item->getQty());
        $this->assertFalse((bool)$item->getIsInStock());
        $this->assertSame('skipped', $action->execute($ctx, ['is_in_stock' => '0'])->getStatus());
    }
}
