<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use Magento\Catalog\Api\CategoryLinkManagementInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\AdminScope;
use MageOS\WorkflowsCatalog\Action\Product\SetCategories;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CategoryRepositoryStub;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use PHPUnit\Framework\TestCase;

/**
 * SKU-42 is in categories 3 and 4. Categories up to 99 exist.
 */
class SetCategoriesTest extends TestCase
{
    private CategoryLinkManagementInterface $links;
    private CatalogFixture $fixture;

    public function setUp(): void
    {
        $this->fixture = new CatalogFixture([new FakeCatalogProduct(values: ['category_ids' => ['3', '4']])]);
        $this->links = new class implements CategoryLinkManagementInterface {
            public array $assigned = [];

            public function assignProductToCategories($productSku, array $categoryIds)
            {
                $this->assigned[] = $categoryIds;
                return true;
            }

            public function getAssignedProducts($categoryId)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
    }

    public function testCategoriesAreAddedRemovedAndReplaced(): void
    {
        $this->change(['category_ids' => '4, 12']);
        $this->change(['category_ids' => '4', 'mode' => 'remove']);
        $result = $this->change(['category_ids' => '12', 'mode' => 'replace']);

        $this->assertSame([[3, 4, 12], [3], [12]], $this->links->assigned);
        $this->assertSame([12], $result->getOutput()['category_ids']);
    }

    public function testRunningTwiceChangesNothing(): void
    {
        foreach ([['category_ids' => '3'], ['category_ids' => '4,3', 'mode' => 'replace']] as $config) {
            $this->assertSame('skipped', $this->change($config)->getStatus());
        }
        $this->assertSame([], $this->links->assigned);
    }

    public function testADeletedCategoryIsAnErrorUnlessTheProductLeavesIt(): void
    {
        $result = $this->change(['category_ids' => '500']);

        $this->assertStringContainsString('500 does not exist', (string)$result->getError());
        $this->assertFalse($result->isRetryable());
        $this->assertSame('skipped', $this->change(['category_ids' => '500', 'mode' => 'remove'])->getStatus());
    }

    public function testUnusableInputIsRefused(): void
    {
        foreach ([
            '"Categories" is empty' => [],
            '"abc" is not the ID of a category' => ['category_ids' => '12,abc'],
            '"-5" is not the ID of a category' => ['category_ids' => '-5'],
            '"0" is not the ID of a category' => ['category_ids' => '0'],
            'Choose at least one' => ['category_ids' => ','],
            'Use add, remove or replace' => ['category_ids' => '12', 'mode' => 'x'],
        ] as $message => $config) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action()->$method(CatalogFixture::ctx(), $config);
                $this->assertTrue($result->isFailure(), $message);
                $this->assertFalse($result->isRetryable());
                $this->assertStringContainsString($message, (string)$result->getError());
            }
        }
        $this->assertSame([], $this->links->assigned);
    }

    public function testTheTestModeNamesTheCategories(): void
    {
        $result = $this->action()->simulate(CatalogFixture::ctx(), ['category_ids' => '12,13']);

        $this->assertSame('Add product SKU-42 to Category 12, Category 13', $result->getOutput()['would']);
        $this->assertSame([], $this->links->assigned);
    }

    private function change(array $config): ActionResultInterface
    {
        return $this->action()->execute(CatalogFixture::ctx(), $config);
    }

    private function action(): SetCategories
    {
        return new SetCategories(
            $this->fixture->productTarget(),
            new CategoryRepositoryStub(),
            $this->links,
            new class extends AdminScope {
                public function __construct()
                {
                }

                public function run(callable $change, int $storeId = 0): mixed
                {
                    return $change();
                }
            },
            $this->fixture->writer
        );
    }
}
