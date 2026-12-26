<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\WorkflowsCatalog\Action\Product\ClearAttribute;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeAttribute;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use PHPUnit\Framework\TestCase;

class ClearAttributeTest extends TestCase
{
    public function testTheValueIsRemovedAndReported(): void
    {
        $fixture = $this->fixture();

        $result = $this->action($fixture)->execute(CatalogFixture::ctx(), ['attribute_code' => 'badge']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([[['SKU-42'], ['badge' => null], 0]], $fixture->writer->writes);
        $this->assertSame('New', $result->getOutput()['previous_value']);
    }

    public function testNothingToRemoveIsNotAnError(): void
    {
        $fixture = $this->fixture();
        $fixture->writer->hasOwnValue = false;

        $result = $this->action($fixture)->execute(CatalogFixture::ctx(storeId: 2), ['attribute_code' => 'badge']);

        $this->assertSame('skipped', $result->getStatus());
        $this->assertStringContainsString('German', $result->getOutput()['reason']);
    }

    public function testRequiredAttributesKeepAValueForAllStoreViews(): void
    {
        foreach (['name', 'url_key', 'visibility'] as $code) {
            $fixture = $this->fixture();
            $result = $this->action($fixture)->execute(CatalogFixture::ctx(), ['attribute_code' => $code]);
            $this->assertTrue($result->isFailure(), $code);
            $this->assertStringContainsString('can\'t be empty', (string)$result->getError());
            $this->assertCount(0, $fixture->writer->writes);
        }
    }

    public function testAStoreViewCanGiveUpItsOwnName(): void
    {
        $fixture = $this->fixture();

        $result = $this->action($fixture)->execute(CatalogFixture::ctx(storeId: 2), ['attribute_code' => 'name']);

        $this->assertTrue($result->isSuccess());
    }

    public function testWithOneStoreViewThereIsNoOtherValueToFallBackTo(): void
    {
        $fixture = $this->fixture();
        $fixture->stores = new StubStores(single: true);

        $result = $this->action($fixture)->execute(
            CatalogFixture::ctx(),
            ['attribute_code' => 'name', 'store_id' => '1']
        );

        $this->assertStringContainsString('can\'t be empty', (string)$result->getError());
        $this->assertCount(0, $fixture->writer->writes);
    }

    public function testProtectedAttributesAreRefused(): void
    {
        foreach (['sku', 'status', 'custom_layout_update'] as $code) {
            $fixture = $this->fixture();
            $result = $this->action($fixture)->execute(CatalogFixture::ctx(), ['attribute_code' => $code]);
            $this->assertTrue($result->isFailure(), $code);
            $this->assertCount(0, $fixture->writer->writes);
        }
    }

    public function testTheTestModeWritesNothing(): void
    {
        $fixture = $this->fixture();

        $result = $this->action($fixture)->simulate(CatalogFixture::ctx(), ['attribute_code' => 'badge']);

        $this->assertSame('Clear "Badge" of product SKU-42 for all store views', $result->getOutput()['would']);
        $this->assertCount(0, $fixture->writer->writes);
    }

    private function fixture(): CatalogFixture
    {
        return new CatalogFixture(
            [new FakeCatalogProduct(values: ['badge' => 'New'])],
            [
                new FakeAttribute('badge'),
                new FakeAttribute('name', flags: ['is_required' => true]),
                new FakeAttribute('url_key'),
                new FakeAttribute('visibility', 'select', 'int', [4 => 'Catalog, Search']),
            ]
        );
    }

    private function action(CatalogFixture $fixture): ClearAttribute
    {
        return new ClearAttribute(
            $fixture->writableAttributes(),
            $fixture->valueParser(),
            $fixture->productTarget(),
            $fixture->storeScope(),
            $fixture->writer
        );
    }
}
