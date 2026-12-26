<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMsi\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\InventoryApi\Api\Data\SourceItemInterface;
use Magento\InventoryApi\Api\SourceItemsDeleteInterface;
use Magento\InventoryApi\Api\SourceItemsSaveInterface;
use Magento\InventoryInStorePickupSalesApi\Api\NotifyOrdersAreReadyForPickupInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Products in several warehouses, and orders that customers pick up
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class SourceTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->needsModule('Magento_InventoryApi');
        $this->holdQueue();
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     * @magentoDataFixture Magento_InventoryApi::Test/_files/sources.php
     */
    public function testAProductComesToAWarehouseAndLeavesIt(): void
    {
        $assigned = $this->workflow('inventory.source.assigned', 'catalog_product', [
            ['product.set_attribute', [
                'attribute_code' => 'meta_title',
                'value' => 'In {{ trigger.source_name }}: {{ trigger.source_qty }}',
            ]],
        ]);
        $unassigned = $this->workflow('inventory.source.unassigned', 'catalog_product', [
            ['product.set_attribute', ['attribute_code' => 'sku', 'value' => '{{ trigger.source_code }}']],
            ['flow.log', ['message' => 'Never']],
        ]);
        $this->save('eu-1', 5);
        $item = $this->save('eu-1', 6);
        $this->work();

        self::assertSame(['complete', ['complete']], $this->outcome($assigned), $this->onlyRun($assigned)['error']);
        $product = $this->om()->get(ProductRepositoryInterface::class)->get('simple', true, 0, true);
        self::assertSame('In EU-source-1: 5', $product->getMetaTitle());

        $this->om()->get(SourceItemsDeleteInterface::class)->execute([$item]);
        $this->work();
        self::assertSame(['failed', ['failed']], $this->outcome($unassigned));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     * @magentoDataFixture Magento_InventoryApi::Test/_files/sources.php
     */
    public function testAnOrderIsReadyForPickup(): void
    {
        $this->needsModule('Magento_InventoryInStorePickupSalesApi');
        $id = $this->workflow('sales.order.ready_for_pickup', 'sales_order', [
            ['order.add_comment', ['comment' => 'Waits in {{ trigger.pickup_location_name }}']],
        ]);
        $this->save('eu-1', 50);
        $orders = $this->om()->get(OrderRepositoryInterface::class);
        $order = $orders->get((int) $this->seededOrder()->getId());
        $order->getExtensionAttributes()->setPickupLocationCode('eu-1');
        $orders->save($order);
        $notify = $this->om()->get(NotifyOrdersAreReadyForPickupInterface::class);
        self::assertTrue($notify->execute([(int) $order->getId()])->isSuccessful());
        $this->work();

        self::assertSame(['complete', ['complete']], $this->outcome($id), $this->onlyRun($id)['error']);
        self::assertContains('Waits in EU-source-1', array_map(
            static fn ($comment): string => (string) $comment->getComment(),
            array_values($this->seededOrder()->getStatusHistories())
        ));
    }

    private function save(string $source, float $quantity): SourceItemInterface
    {
        $item = $this->om()->create(SourceItemInterface::class);
        $item->setSku('simple');
        $item->setSourceCode($source);
        $item->setQuantity($quantity);
        $item->setStatus(SourceItemInterface::STATUS_IN_STOCK);
        $this->om()->get(SourceItemsSaveInterface::class)->execute([$item]);
        return $item;
    }
}
