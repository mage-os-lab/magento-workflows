<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Variable;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Product\Pictures;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use PHPUnit\Framework\TestCase;

/**
 * Pictures of products for emails
 *
 * @magentoAppArea crontab
 * @magentoDbIsolation enabled
 */
class PictureTest extends TestCase
{
    private ObjectManagerInterface $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAProductHasThePictureOfTheShop(): void
    {
        $id = (int) $this->objectManager->get(ProductRepositoryInterface::class)->get('simple')->getId();
        $pictures = $this->objectManager->get(Pictures::class);
        $this->setPicture($id, 'no_selection');
        $this->assertSame([], $pictures->getUrls([$id]));

        $this->setPicture($id, '/b/a/bag.jpg');
        $stores = $this->objectManager->get(StoreManagerInterface::class);
        $stores->setCurrentStore(0);
        $url = $pictures->getUrls([$id, 999999])[$id];
        // In the size of the shop, which Magento makes when it is opened
        $this->assertMatchesRegularExpression('#^http://.+/media/catalog/product/cache/\\w{32}/b/a/bag\\.jpg$#', $url);
        $this->assertSame(0, (int) $stores->getStore()->getId());

        $payload = $this->objectManager->get(TriggerPayload::class)->complete('catalog_product', $id, []);
        $this->assertSame($url, $payload['image_url']);
        $found = $this->objectManager->get(ActionPool::class)->get('data.find_products')->getExample([
            'conditions' => json_encode(['type' => 'search.group', 'aggregator' => 'all', 'value' => '1', 'conditions' => [
                ['type' => 'search.field', 'attribute' => 'sku', 'operator' => '==', 'value' => 'simple'],
            ]]),
        ]);
        $this->assertSame($url, $found['image_url']);

        $values = $this->objectManager->get(VariableCatalog::class)
            ->getVariables('event', 'catalog.product.updated', 'catalog_product', $id);
        $labels = array_column($values, 'label', 'path');
        $this->assertSame('Picture', $labels['trigger.image_url']);
        $this->assertSame([], preg_grep('/media_gallery|small_image|thumbnail/', array_keys($labels)));
    }

    /**
     * "workflow:run" and "workflow:template:install" work in an area of their own
     *
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testACommandFindsThePicture(): void
    {
        $id = (int) $this->objectManager->get(ProductRepositoryInterface::class)->get('simple')->getId();
        $this->setPicture($id, '/b/a/bag.jpg');

        $urls = $this->objectManager->get(State::class)->emulateAreaCode(
            Area::AREA_GLOBAL,
            fn (): array => $this->objectManager->create(Pictures::class)->getUrls([$id])
        );
        $this->assertStringEndsWith('/b/a/bag.jpg', $urls[$id]);
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/quote_with_configurable_product.php
     */
    public function testACartShowsTheChosenVariant(): void
    {
        $cart = $this->objectManager->create(Quote::class)->load('test_cart_with_configurable', 'reserved_order_id');
        $rows = $cart->getAllItems();
        $this->setPicture((int) $rows[0]->getProductId(), '/a/l/all.jpg');
        $this->assertStringEndsWith('/a/l/all.jpg', $this->getPicture((int) $cart->getId()));

        $this->setPicture((int) $rows[1]->getProductId(), '/b/l/black.jpg');
        $this->assertStringEndsWith('/b/l/black.jpg', $this->getPicture((int) $cart->getId()));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testWhatAnEventSaysAboutTheProductsStays(): void
    {
        $order = $this->objectManager->create(Order::class)->loadByIncrementId('100000001');
        $item = array_values($order->getAllItems())[0];
        $this->setPicture((int) $item->getProductId(), '/b/a/bag.jpg');
        $items = $this->objectManager->get(TriggerPayload::class)->complete('sales_order', (int) $order->getId(), [
            'items' => [
                ['item_id' => (int) $item->getId(), 'name' => 'Its name back then'],
                ['item_id' => 999999, 'name' => 'Deleted since then'],
            ],
        ])['items'];

        $this->assertSame('Its name back then', $items[0]['name']);
        $this->assertStringEndsWith('/b/a/bag.jpg', $items[0]['image_url']);
        $this->assertSame(['item_id' => 999999, 'name' => 'Deleted since then'], $items[1]);
    }

    private function getPicture(int $cartId): string
    {
        return $this->objectManager->get(HydrationProviderInterface::class)
            ->getEntity('quote', $cartId, true)->getData('items')[0]['image_url'];
    }

    private function setPicture(int $productId, string $file): void
    {
        $this->objectManager->get(Action::class)->updateAttributes([$productId], ['image' => $file], 0);
    }
}
