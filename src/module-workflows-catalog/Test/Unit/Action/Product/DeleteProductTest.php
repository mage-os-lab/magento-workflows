<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Product\Relation;
use Magento\Framework\Registry;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsCatalog\Action\Product\DeleteProduct;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use PHPUnit\Framework\TestCase;

class DeleteProductTest extends TestCase
{
    private ProductRepositoryInterface $repository;

    public function setUp(): void
    {
        $this->repository = (new CatalogFixture([
            new FakeCatalogProduct(type: 'configurable', variantIds: [7, 8]),
            new FakeCatalogProduct(7, 'S'),
            new FakeCatalogProduct(8, 'M'),
        ]))->productRepository();
    }

    public function testNothingIsDeletedWithoutTheConfirmation(): void
    {
        foreach ([[], ['confirm' => '0'], ['confirm' => 'no']] as $config) {
            $result = $this->execute($config);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
        }
        $this->assertSame([], $this->repository->deleted);
    }

    public function testOnlyTheProductIsDeletedUnlessVariantsAreChosen(): void
    {
        $result = $this->execute(['confirm' => '1']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['SKU-42'], $this->repository->deleted);
        $this->assertSame(0, $result->getOutput()['deleted_variants']);
    }

    public function testVariantsOfOtherProductsAreKept(): void
    {
        $result = $this->execute(['confirm' => '1', 'delete_variants' => '1']);

        $this->assertSame(['S', 'SKU-42'], $this->repository->deleted);
        $this->assertSame(1, $result->getOutput()['deleted_variants']);
    }

    public function testRunningTwiceIsFine(): void
    {
        $this->execute(['confirm' => '1']);

        $this->assertSame('skipped', $this->execute(['confirm' => '1'])->getStatus());
    }

    public function testTheTestModeDeletesNothing(): void
    {
        $result = $this->action()->simulate(CatalogFixture::ctx(), ['confirm' => '1', 'delete_variants' => '1']);

        $this->assertSame('Delete product SKU-42 (Product 42) and 1 variants', $result->getOutput()['would']);
        $this->assertSame([], $this->repository->deleted);
    }

    public function testItHasItsOwnPermission(): void
    {
        $this->assertSame('MageOS_Workflows::action_catalog_delete', $this->action()->getAclResource());
        $this->assertStringContainsString(
            'MageOS_Workflows::action_catalog_delete',
            (string)file_get_contents(dirname(__DIR__, 4) . '/etc/acl.xml')
        );
    }

    private function execute(array $config): ActionResultInterface
    {
        return $this->action()->execute(CatalogFixture::ctx(), $config);
    }

    private function action(): DeleteProduct
    {
        return new DeleteProduct(
            $this->repository,
            new ProductTarget($this->repository, CatalogFixture::loopItems()),
            new class extends Relation {
                public function __construct()
                {
                }

                public function getRelationsByChildren(array $childrenIds): array
                {
                    return [7 => ['42'], 8 => ['42', '99']];
                }
            },
            new class implements UrlFinderInterface {
                public function findOneByData(array $data)
                {
                    return null;
                }

                public function findAllByData(array $data)
                {
                    return [];
                }
            },
            new Registry()
        );
    }
}
