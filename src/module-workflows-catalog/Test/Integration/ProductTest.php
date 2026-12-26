<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Integration;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Products and categories that change
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Catalog/_files/product_simple.php
 */
class ProductTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->holdQueue();
    }

    public function testANewPriceStartsASaleAndTheNextWorkflowHearsOfIt(): void
    {
        $price = $this->workflow('catalog.product.price_changed', 'catalog_product', [
            ['product.set_special_price', ['price' => '{{ trigger.to_price | times: 0.5 }}', 'to_date' => '+7 days']],
            ['product.set_status', ['status' => 'disabled']],
        ], $this->condition('MageOS\WorkflowsCatalog\Model\Rule\Condition\Product', 'sku', '==', 'simple'));
        $status = $this->workflow('catalog.product.status_changed', 'catalog_product', [
            ['flow.log', ['message' => '{{ trigger.sku }}: {{ trigger.from_status }} to {{ trigger.to_status }}']],
        ]);
        $this->products()->save($this->products()->get('simple')->setPrice(20));
        $this->work();

        $run = $this->onlyRun($price);
        self::assertSame(['complete', 'complete'], $run['steps'], $run['error']);
        self::assertSame(20.0, (float) $run['trigger']['to_price']);
        $product = $this->products()->get('simple', true, 0, true);
        self::assertSame(
            [20.0, 10.0, Status::STATUS_DISABLED],
            [(float) $product->getPrice(), (float) $product->getSpecialPrice(), (int) $product->getStatus()]
        );
        self::assertNotNull($product->getSpecialToDate());
        self::assertSame('complete', $this->onlyRun($status)['status']);
        self::assertStringStartsWith('simple: ', $this->onlyRun($status)['output']['message']);
    }

    public function testAPriceThatIsNoNumberFailsAndTheProductStaysAsItIs(): void
    {
        $id = $this->workflow('catalog.product.updated', 'catalog_product', [
            ['product.set_special_price', ['price' => '{{ trigger.name }}']],
            ['product.delete', ['confirm' => true]],
        ]);
        $this->products()->save($this->products()->get('simple')->setName('Bag'));
        $this->work();

        self::assertSame(['failed', ['failed']], $this->outcome($id));
        self::assertStringContainsString('Bag', $this->onlyRun($id)['error']);
        self::assertNull($this->products()->get('simple', true, 0, true)->getSpecialPrice());
    }

    public function testANewCategoryIsChanged(): void
    {
        $id = $this->workflow('catalog.category.created', 'catalog_category', [
            ['category.set_attribute', ['attribute_code' => 'include_in_menu', 'value' => '0']],
        ]);
        $category = $this->om()->create(CategoryInterface::class)
            ->setName('Bags')->setParentId(2)->setIsActive(true)->setIncludeInMenu(true);
        $categoryId = (int) $this->categories()->save($category)->getId();
        $this->work();

        self::assertSame(['complete', ['complete']], $this->outcome($id), $this->onlyRun($id)['error']);
        self::assertSame($categoryId, $this->onlyRun($id)['entity']);
        self::assertSame('0', (string) $this->db()->fetchOne(
            'SELECT v.value FROM ' . $this->table('catalog_category_entity_int') . ' v JOIN '
            . $this->table('eav_attribute') . ' a USING (attribute_id) WHERE a.attribute_code = ? AND v.entity_id = ?',
            ['include_in_menu', $categoryId]
        ));
    }

    private function products(): ProductRepositoryInterface
    {
        return $this->om()->get(ProductRepositoryInterface::class);
    }

    private function categories(): CategoryRepositoryInterface
    {
        return $this->om()->get(CategoryRepositoryInterface::class);
    }
}
