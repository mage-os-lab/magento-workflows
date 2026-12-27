<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use MageOS\WorkflowsCatalog\Action\Product\SetStatus;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use PHPUnit\Framework\TestCase;

class SetStatusTest extends TestCase
{
    public function testAProductIsDisabledInTheChosenStoreView(): void
    {
        $fixture = new CatalogFixture([new FakeCatalogProduct(values: ['status' => 1])]);

        $result = $this->action($fixture)->execute(
            CatalogFixture::ctx(),
            ['status' => 'disabled', 'store_id' => '2']
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame([[['SKU-42'], ['status' => 2], 2]], $fixture->writer->writes);
        $this->assertSame('enabled', $result->getOutput()['previous_status']);
    }

    public function testUnusableInputIsRefused(): void
    {
        foreach ([[], ['status' => 'maybe'], ['status' => 'enabled', 'sku' => 'NOPE']] as $config) {
            $fixture = new CatalogFixture([new FakeCatalogProduct()]);
            $result = $this->action($fixture)->execute(CatalogFixture::ctx(), $config);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
            $this->assertCount(0, $fixture->writer->writes);
        }
    }

    public function testTheTestModeWritesNothing(): void
    {
        $fixture = new CatalogFixture([new FakeCatalogProduct()]);

        $result = $this->action($fixture)->simulate(CatalogFixture::ctx(), ['status' => 'enabled']);

        $this->assertSame('Set product SKU-42 to enabled for all store views', $result->getOutput()['would']);
        $this->assertCount(0, $fixture->writer->writes);
    }

    private function action(CatalogFixture $fixture): SetStatus
    {
        return new SetStatus($fixture->productTarget(), $fixture->storeScope(), $fixture->writer);
    }
}
