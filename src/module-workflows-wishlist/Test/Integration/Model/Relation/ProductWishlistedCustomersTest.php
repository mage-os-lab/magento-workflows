<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Test\Integration\Model\Relation;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\DataObject;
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
     * @return int[]
     */
    private function search(string $operator, string $skus): array
    {
        $source = Bootstrap::getObjectManager()->get(ActionPool::class)->get('data.find_customers')->getSource();
        $found = Bootstrap::getObjectManager()->get(RecordSearch::class)->find($source, (string)json_encode([
            'type' => 'search.group', 'aggregator' => 'all', 'value' => '1', 'conditions' => [[
                'type' => 'search.field', 'attribute' => 'wishlist_skus', 'operator' => $operator, 'value' => $skus,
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
