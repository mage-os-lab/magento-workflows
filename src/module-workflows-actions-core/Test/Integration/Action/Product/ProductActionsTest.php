<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Product;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\WorkflowsCatalog\Action\Product\AssignWebsites;
use MageOS\WorkflowsCatalog\Action\Product\ClearAttribute;
use MageOS\WorkflowsCatalog\Action\Product\DeleteProduct;
use MageOS\WorkflowsCatalog\Action\Product\SetAttribute;
use MageOS\WorkflowsCatalog\Action\Product\SetCategories;
use MageOS\WorkflowsCatalog\Action\Product\SetProductLinks;
use MageOS\WorkflowsCatalog\Action\Product\SetSpecialPrice;

/**
 * The product actions against real products.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ProductActionsTest extends ProductActionTestCase
{
    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAWordAsPriceIsRefusedAndThePriceStays(): void
    {
        $result = $this->resolve(SetAttribute::class)->execute(
            $this->buildContext($this->productId()),
            ['attribute_code' => 'price', 'value' => 'twelve']
        );

        $this->assertTrue($result->isFailure());
        $this->assertEquals(10, $this->product()->getPrice());
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAnOptionIsFoundByItsName(): void
    {
        $result = $this->resolve(SetAttribute::class)->execute(
            $this->buildContext($this->productId()),
            ['attribute_code' => 'visibility', 'value' => 'Not Visible Individually', 'store_id' => '0']
        );

        $this->assertTrue($result->isSuccess(), (string)$result->getError());
        $this->assertEquals(Visibility::VISIBILITY_NOT_VISIBLE, $this->product()->getVisibility());
    }

    /**
     * The new store view creates tables, which a running transaction can't see.
     *
     * @magentoDbIsolation disabled
     * @magentoDataFixture Magento/Store/_files/second_store.php
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAStoreViewGivesUpItsOwnValue(): void
    {
        $ctx = $this->buildContext($this->productId());
        $config = ['attribute_code' => 'meta_title'];
        $this->resolve(SetAttribute::class)->execute($ctx, $config + ['value' => 'Only here']);
        $this->assertSame('Only here', $this->product(1)->getData('meta_title'));

        $result = $this->resolve(ClearAttribute::class)->execute($ctx, $config);

        $this->assertTrue($result->isSuccess(), (string)$result->getError());
        $this->assertSame('meta title', $this->product(1)->getData('meta_title'));
        $this->assertSame('skipped', $this->resolve(ClearAttribute::class)->execute($ctx, $config)->getStatus());
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAShopWithOneStoreViewHasOneValue(): void
    {
        $ctx = $this->buildContext($this->productId());
        $config = ['attribute_code' => 'meta_title'];
        $this->resolve(SetAttribute::class)->execute($ctx, $config + ['value' => 'New']);
        $this->assertSame('New', $this->product()->getData('meta_title'));

        $this->assertTrue($this->resolve(ClearAttribute::class)->execute($ctx, $config)->isSuccess());
        $this->assertNull($this->product(1)->getData('meta_title'));

        // There is no value for all store views to fall back to
        $name = $this->resolve(ClearAttribute::class)->execute($ctx, ['attribute_code' => 'name', 'store_id' => '1']);
        $this->assertStringContainsString('can\'t be empty', (string)$name->getError());
        $this->assertSame('Simple Product', $this->product()->getName());
    }

    /**
     * Saving the product in a queue consumer used to copy all its values into the default store view
     *
     * @magentoDataFixture Magento/Store/_files/website.php
     * @magentoDataFixture Magento/Catalog/_files/category.php
     * @magentoDataFixture Magento/Catalog/_files/multiple_products.php
     */
    public function testChangesDontCreateStoreViewValues(): void
    {
        $ctx = $this->buildContext($this->productId('simple1'));
        $website = $this->resolve(\Magento\Store\Api\WebsiteRepositoryInterface::class)->get('test');
        $entities = [
            'catalog_product_entity_varchar' => $this->productId('simple1'),
            'catalog_category_entity_varchar' => 333,
        ];
        $count = fn (): array => array_map($this->countStoreValues(...), array_keys($entities), $entities);
        $before = $count();

        $results = [
            $this->resolve(AssignWebsites::class)->execute($ctx, ['website_ids' => (string)$website->getId()]),
            $this->resolve(SetCategories::class)->execute($ctx, ['category_ids' => '333']),
            $this->resolve(SetProductLinks::class)->execute($ctx, ['link_type' => 'upsell', 'skus' => 'simple2']),
        ];

        foreach ($results as $result) {
            $this->assertTrue($result->isSuccess(), (string)$result->getError());
        }
        $product = $this->product(0, 'simple1');
        $this->assertContains((string)$website->getId(), array_map('strval', $product->getWebsiteIds()));
        $this->assertContains('333', array_map('strval', $product->getCategoryIds()));
        $this->assertSame('simple2', $product->getUpSellProducts()[0]->getSku());
        $this->assertSame($before, $count());
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testASaleOnAConfigurableProductReachesItsVariants(): void
    {
        $result = $this->resolve(SetSpecialPrice::class)->execute(
            $this->buildContext($this->productId('configurable')),
            ['price' => '3', 'store_id' => '0']
        );

        $this->assertTrue($result->isSuccess(), (string)$result->getError());
        $this->assertEquals(3, $this->product(0, 'simple_10')->getSpecialPrice());
        $this->assertEquals(3, $this->product(0, 'simple_20')->getSpecialPrice());
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     * @magentoAppArea crontab
     */
    public function testAProductIsDeletedWithItsVariants(): void
    {
        $ctx = $this->buildContext($this->productId('configurable'));
        $action = $this->resolve(DeleteProduct::class);
        $this->assertTrue($action->execute($ctx, [])->isFailure());

        $result = $action->execute($ctx, ['confirm' => '1', 'delete_variants' => '1']);

        $this->assertTrue($result->isSuccess(), (string)$result->getError());
        $this->assertSame(2, $result->getOutput()['deleted_variants']);
        $this->assertSame('configurable-product.html', $result->getOutput()['url_path']);
        $this->assertSame('skipped', $action->execute($ctx, ['confirm' => '1'])->getStatus());
        $this->expectException(NoSuchEntityException::class);
        $this->product(0, 'simple_10');
    }

    private function product(int $storeId = 0, string $sku = 'simple'): Product
    {
        return $this->resolve(ProductRepositoryInterface::class)->get($sku, false, $storeId, true);
    }

    private function productId(string $sku = 'simple'): int
    {
        return (int)$this->product(0, $sku)->getId();
    }

    private function countStoreValues(string $table, int $entityId): int
    {
        $resource = $this->resolve(ResourceConnection::class);
        $connection = $resource->getConnection();
        return (int)$connection->fetchOne(
            $connection->select()->from($resource->getTableName($table), 'COUNT(*)')
                ->where('store_id > 0')->where('entity_id = ?', $entityId)
        );
    }
}
