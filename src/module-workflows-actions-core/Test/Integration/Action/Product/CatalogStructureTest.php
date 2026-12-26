<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Product;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use MageOS\WorkflowsCatalog\Action\Category\SetAttribute as SetCategoryAttribute;
use MageOS\WorkflowsCatalog\Action\Product\CreateAttribute;
use MageOS\WorkflowsCatalog\Action\Product\SetAttribute;

/**
 * Category attributes and new product attributes in a real catalog.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CatalogStructureTest extends ProductActionTestCase
{
    /**
     * A new store gets tables of its own, which an open transaction can't see.
     *
     * @magentoDbIsolation disabled
     * @magentoDataFixture Magento/Store/_files/second_store.php
     * @magentoDataFixture Magento/Catalog/_files/category.php
     */
    public function testAStoreViewGetsOnlyTheChangedCategoryValue(): void
    {
        $action = $this->resolve(SetCategoryAttribute::class);
        $config = ['category_id' => '333', 'attribute_code' => 'description', 'store_id' => '1'];

        $result = $action->execute($this->buildContext(1), $config + ['value' => 'Only here']);

        $this->assertTrue($result->isSuccess(), (string)$result->getError());
        $this->assertSame('Only here', $this->description(1));
        $this->assertNull($this->description(0));
        $resource = $this->resolve(ResourceConnection::class);
        foreach (['varchar' => 0, 'int' => 0, 'text' => 1] as $type => $expected) {
            $select = $resource->getConnection()->select()
                ->from($resource->getTableName('catalog_category_entity_' . $type), 'COUNT(*)')
                ->where('store_id = 1')->where('entity_id = 333');
            $this->assertEquals($expected, $resource->getConnection()->fetchOne($select), $type);
        }

        $this->assertTrue($action->execute($this->buildContext(1), $config + ['mode' => 'clear'])->isSuccess());
        $this->assertNull($this->description(1));
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testANewAttributeCanBeUsedByTheNextStep(): void
    {
        $ctx = $this->buildContext((int)$this->resolve(ProductRepositoryInterface::class)->get('simple')->getId());
        $config = ['label' => 'Workflow season', 'input' => 'select', 'options' => 'Summer,Winter'];

        $created = $this->resolve(CreateAttribute::class)->execute($ctx, $config);
        $this->assertTrue($created->isSuccess(), (string)$created->getError());
        $set = $this->resolve(SetAttribute::class)->execute(
            $ctx,
            ['attribute_code' => $created->getOutput()['attribute_code'], 'value' => 'winter']
        );

        $this->assertTrue($set->isSuccess(), (string)$set->getError());
        $this->assertSame('Winter', $set->getOutput()['value']);
        $this->assertSame('skipped', $this->resolve(CreateAttribute::class)->execute($ctx, $config)->getStatus());
    }

    private function description(int $storeId): ?string
    {
        $repository = $this->resolve(CategoryRepositoryInterface::class);
        $repository->_resetState();
        return $repository->get(333, $storeId)->getData('description');
    }
}
