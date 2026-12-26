<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use MageOS\WorkflowsCatalog\Action\Product\SetSpecialPrice;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use PHPUnit\Framework\TestCase;

class SetSpecialPriceTest extends TestCase
{
    public function testPriceAndDatesAreWrittenTogether(): void
    {
        $fixture = new CatalogFixture([new FakeCatalogProduct()]);

        $result = $this->action($fixture)->execute(CatalogFixture::ctx(), ['price' => '19.90', 'to_date' => '2027-01-31']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            [[['SKU-42'], [
                'special_price' => 19.9,
                'special_from_date' => null,
                'special_to_date' => '2027-01-31',
            ], 0]],
            $fixture->writer->writes
        );
    }

    public function testClearingRemovesTheDatesToo(): void
    {
        $fixture = new CatalogFixture([new FakeCatalogProduct(values: ['special_price' => '5.000000'])]);

        $result = $this->action($fixture)->execute(CatalogFixture::ctx(), ['price' => '5', 'clear' => '1']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(
            ['special_price' => null, 'special_from_date' => null, 'special_to_date' => null],
            $fixture->writer->writes[0][1]
        );
    }

    public function testAPriceThatIsAlreadySetIsNothingToDo(): void
    {
        $values = ['special_price' => '5.000000', 'special_from_date' => '2026-01-01 00:00:00'];
        foreach ([
            [['price' => '5'], 'skipped'],
            [['price' => '5', 'to_date' => '2030-01-01'], 'success'],
            [['price' => '6'], 'success'],
            [['clear' => '1'], 'success'],
        ] as [$config, $expected]) {
            $fixture = new CatalogFixture([new FakeCatalogProduct(values: $values)]);
            $result = $this->action($fixture)->execute(CatalogFixture::ctx(), $config + ['store_id' => '0']);
            $this->assertSame($expected, $result->getStatus(), (string)json_encode($config));
        }
        $fixture = new CatalogFixture([new FakeCatalogProduct()]);
        $this->assertSame(
            'Product SKU-42 has no special price.',
            $this->action($fixture)->execute(CatalogFixture::ctx(), ['clear' => '1'])->getOutput()['reason']
        );
    }

    public function testAConfigurableProductPassesThePriceToItsVariants(): void
    {
        $fixture = new CatalogFixture([
            new FakeCatalogProduct(type: 'configurable', variantIds: [7, 8]),
            new FakeCatalogProduct(7, 'S'),
            new FakeCatalogProduct(8, 'M'),
        ]);

        $result = $this->action($fixture)->execute(CatalogFixture::ctx(), ['price' => '5']);

        $this->assertSame(['S', 'M'], $fixture->writer->writes[0][0]);
        $this->assertSame(2, $result->getOutput()['product_count']);
    }

    public function testUnusableInputIsRefusedWithAReason(): void
    {
        $cases = [
            '"Special price" is empty' => [],
            'between 0 and 99999999' => ['price' => '-5'],
            'between 0 and' => ['price' => '1e999'],
            '"ten" is not a price' => ['price' => 'ten'],
            '"2026-13-45" is not a date' => ['price' => '10', 'from_date' => '2026-13-45'],
            '"soon" is not a date' => ['price' => '10', 'to_date' => 'soon'],
            'before the last day' => ['price' => '10', 'from_date' => '2026-12-31', 'to_date' => '2026-12-25'],
        ];
        foreach ($cases as $message => $config) {
            foreach (['execute', 'simulate'] as $method) {
                $fixture = new CatalogFixture([new FakeCatalogProduct()]);
                $result = $this->action($fixture)->$method(CatalogFixture::ctx(), $config);
                $this->assertTrue($result->isFailure(), $message);
                $this->assertFalse($result->isRetryable());
                $this->assertStringContainsString($message, (string)$result->getError());
                $this->assertCount(0, $fixture->writer->writes);
            }
        }
    }

    public function testAGroupedProductHasNoPrice(): void
    {
        $fixture = new CatalogFixture([new FakeCatalogProduct(type: 'grouped')]);

        $result = $this->action($fixture)->execute(CatalogFixture::ctx(), ['price' => '5']);

        $this->assertStringContainsString('grouped product', (string)$result->getError());
    }

    private function action(CatalogFixture $fixture): SetSpecialPrice
    {
        return new SetSpecialPrice(
            $fixture->productTarget(),
            $fixture->storeScope(),
            $fixture->dateParser(),
            $fixture->writer,
            $fixture->productRepository()
        );
    }
}
