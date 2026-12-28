<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Test\Integration\Model\Relation;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Indexer\IndexerRegistry;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\Wishlist\Model\WishlistFactory;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\WorkflowsWishlist\Model\Relation\Resolver\ProductWishlistedCustomers;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ProductWishlistedCustomersTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testFindsCustomersOfTheChosenVariantOnly(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $product = $objectManager->get(ProductRepositoryInterface::class)->get('configurable');
        $attributes = $product->getTypeInstance()->getConfigurableAttributes($product);
        $attribute = $attributes->getFirstItem()->getProductAttribute();
        [$chosen, $other] = array_values($product->getTypeInstance()->getUsedProducts($product));
        $wishlist = $objectManager->get(WishlistFactory::class)->create()->loadByCustomerId(1, true);
        $wishlist->addNewItem($product, new DataObject([
            'super_attribute' => [$attribute->getId() => $chosen->getData($attribute->getAttributeCode())],
        ]));
        $wishlist->save();

        $this->assertSame([1], $this->find((int)$product->getId()));
        $this->assertSame([1], $this->find((int)$chosen->getId()));
        $this->assertSame([], $this->find((int)$other->getId()));

        // The condition of "Get Customers" sees it the same way
        $this->assertSame([1], $this->search('()', 'Configurable'));
        $this->assertSame([1], $this->search('()', $other->getSku() . ', ' . $chosen->getSku()));
        $this->assertSame([], $this->search('()', $other->getSku()));
        $this->assertSame([1], $this->search('!()', $other->getSku()));
        $this->assertSame([], $this->search('{}', $other->getSku() . ', ' . $chosen->getSku()));
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Magento/Catalog/_files/multiple_products.php
     */
    public function testOnlyTheLatestEntryIsTheLatestAndAnOldOneIsNoAddition(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $products = $objectManager->get(ProductRepositoryInterface::class);
        $wishlist = $objectManager->get(WishlistFactory::class)->create()->loadByCustomerId(1, true);
        $first = $wishlist->addNewItem((int)$products->get('simple2')->getId());
        $second = $wishlist->addNewItem((int)$products->get('simple1')->getId());

        $this->assertSame([], $this->search('==', (string)$first->getId(), 'wishlist_latest_item'));
        $this->assertSame([1], $this->search('==', (string)$second->getId(), 'wishlist_latest_item'));
        $ids = [(int)$first->getProductId(), (int)$second->getProductId()];
        $this->assertEqualsCanonicalizing($ids, $this->search('()', '1', 'wishlist_customers', 'data.find_products'));
        $this->assertSame([], $this->search('()', '999', 'wishlist_customers', 'data.find_products'));
        $this->assertNotContains($ids[0], $this->search('!()', '1', 'wishlist_customers', 'data.find_products'));

        // Added again on another page: the entry comes from the database and only its quantity goes up.
        // Magento finds products of the catalog only.
        $database = $objectManager->get(ResourceConnection::class);
        $database->getConnection()->insert($database->getTableName('catalog_category_product_index_store1'), [
            'category_id' => $objectManager->get(StoreManagerInterface::class)->getStore()->getRootCategoryId(),
            'product_id' => $second->getProductId(), 'store_id' => 1, 'visibility' => 4,
        ]);
        $objectManager->get(IndexerRegistry::class)->get('catalog_product_price')->reindexRow($second->getProductId());
        $this->assertNull($second->getOrigData('wishlist_item_id'));
        $again = $objectManager->get(WishlistFactory::class)->create()->loadByCustomerId(1)
            ->addNewItem((int)$products->get('simple1')->getId());
        $this->assertSame((int)$second->getId(), (int)$again->getId());
        $this->assertNotNull($again->getOrigData('wishlist_item_id'));
    }

    /**
     * @return int[]
     */
    private function search(
        string $operator,
        string $value,
        string $field = 'wishlist_skus',
        string $action = 'data.find_customers'
    ): array
    {
        $source = Bootstrap::getObjectManager()->get(ActionPool::class)->get($action)->getSource();
        $found = Bootstrap::getObjectManager()->get(RecordSearch::class)->find($source, (string)json_encode([
            'type' => 'search.group', 'aggregator' => 'all', 'value' => '1', 'conditions' => [[
                'type' => 'search.field', 'attribute' => $field, 'operator' => $operator, 'value' => $value,
            ]],
        ]));
        return array_map('intval', array_column($found, 'entity_id'));
    }

    /**
     * @return int[]
     */
    private function find(int $productId): array
    {
        return Bootstrap::getObjectManager()->get(ProductWishlistedCustomers::class)
            ->resolveIds(new DataObject(['entity_id' => $productId]), null);
    }
}
