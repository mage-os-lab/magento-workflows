<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Model\Product;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCatalog\Action\Product\AssignWebsites;
use MageOS\WorkflowsCatalog\Action\Product\ClearAttribute;
use MageOS\WorkflowsCatalog\Action\Product\DeleteProduct;
use MageOS\WorkflowsCatalog\Action\Product\SetAttribute;
use MageOS\WorkflowsCatalog\Action\Product\SetCategories;
use MageOS\WorkflowsCatalog\Action\Product\SetProductLinks;
use MageOS\WorkflowsCatalog\Action\Product\SetSpecialPrice;
use MageOS\WorkflowsCatalog\Action\Product\SetStatus;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use PHPUnit\Framework\TestCase;

class ProductTargetTest extends TestCase
{
    /**
     * An order item keeps the ID and SKU of a product that was deleted
     */
    public function testTellsADeletedProductOfAnItemFromAWrongSku(): void
    {
        $target = (new CatalogFixture())->productTarget();
        foreach ([[], ['sku' => 'old']] as $config) {
            $ctx = new ExecutionContext(new WorkflowExecutionStub(entityId: 42), [], [], ['entity_type' => 'none']);
            $ctx->enterItem(0, ['product_id' => 8, 'sku' => 'old']);
            try {
                $target->resolve($config, $ctx);
                $this->fail('A deleted product was found');
            } catch (MissingRecordException $e) {
                $this->assertTrue($e->getMessage() !== '');
            }
        }
        $this->expectException(NoSuchEntityException::class);
        $target->resolve(['sku' => 'typo'], $ctx);
    }

    /**
     * An empty variable must not delete or change the product of the workflow instead
     */
    public function testAnEmptyVariableIsNeverTheProductOfTheWorkflow(): void
    {
        foreach ([
            AssignWebsites::class,
            ClearAttribute::class,
            DeleteProduct::class,
            SetAttribute::class,
            SetCategories::class,
            SetProductLinks::class,
            SetSpecialPrice::class,
            SetStatus::class,
        ] as $class) {
            $action = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
            $this->assertInstanceOf(ConfigFieldTypesInterface::class, $action);
            $this->assertSame(
                ConfigFieldTypesInterface::OPTIONAL,
                $action->getConfigFieldTypes()[ProductTarget::FIELD] ?? null,
                $class
            );
        }
    }
}
