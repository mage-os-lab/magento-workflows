<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsUrlRewrite\Test\Integration;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\UrlRewrite\Service\V1\Data\UrlRewrite;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * The address of a product that is gone leads somewhere else
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Catalog/_files/product_simple.php
 */
class DeletedProductTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->holdQueue();
    }

    public function testADeletedProductGetsARedirect(): void
    {
        $id = $this->workflow('catalog.product.deleted', 'catalog_product', [
            ['redirect.create', ['from' => '{{ trigger.url_path }}', 'to' => 'men/bags.html', 'type' => '301']],
        ]);
        $path = (string) $this->find('simple-product.html')?->getRequestPath();
        self::assertNotSame('', $path);
        $this->om()->get(ProductRepositoryInterface::class)->deleteById('simple');
        self::assertNull($this->find($path));
        $this->work();

        self::assertSame(['complete', ['complete']], $this->outcome($id), $this->onlyRun($id)['error']);
        $redirect = $this->find($path);
        self::assertSame(['men/bags.html', 301], [$redirect->getTargetPath(), (int) $redirect->getRedirectType()]);
    }

    public function testActiveCmsIdentifierIsReservedEvenWithoutARewrite(): void
    {
        $resource = $this->om()->get(ResourceConnection::class);
        $resource->getConnection()->delete($resource->getTableName('url_rewrite'), [
            'request_path = ?' => 'home',
            'store_id = ?' => 1,
        ]);
        self::assertNull($this->find('home'));
        $id = $this->workflow('catalog.product.updated', 'catalog_product', [
            ['redirect.create', ['from' => 'home', 'to' => 'new.html']],
        ]);
        $products = $this->om()->get(ProductRepositoryInterface::class);
        $products->save($products->get('simple')->setName('Bag'));
        $this->work();

        self::assertSame(['failed', ['failed']], $this->outcome($id));
        self::assertNull($this->find('home'));
    }

    public function testAPageThatExistsIsNeverHidden(): void
    {
        $id = $this->workflow('catalog.product.updated', 'catalog_product', [
            ['redirect.create', ['from' => 'simple-product.html', 'to' => 'men/bags.html', 'replace' => true]],
            ['redirect.create', ['from' => 'old.html', 'to' => 'new.html']],
        ]);
        $products = $this->om()->get(ProductRepositoryInterface::class);
        $products->save($products->get('simple')->setName('Bag'));
        $this->work();

        self::assertSame(['failed', ['failed']], $this->outcome($id));
        self::assertSame(0, (int) $this->find('simple-product.html')->getRedirectType());
        self::assertNull($this->find('old.html'));
    }

    private function find(string $path): ?UrlRewrite
    {
        return $this->om()->get(UrlFinderInterface::class)
            ->findOneByData([UrlRewrite::REQUEST_PATH => $path, UrlRewrite::STORE_ID => 1]);
    }
}
