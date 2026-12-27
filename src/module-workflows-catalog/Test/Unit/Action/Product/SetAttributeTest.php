<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Action\Product;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsCatalog\Action\Product\SetAttribute;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeAttribute;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeCatalogProduct;
use PHPUnit\Framework\TestCase;

class SetAttributeTest extends TestCase
{
    public function testTheNameOfAnOptionIsStoredAsItsId(): void
    {
        $fixture = $this->fixture();

        $result = $this->change($fixture, ['attribute_code' => 'color', 'value' => 'red', 'store_id' => '2']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame([[['SKU-42'], ['color' => '58'], 2]], $fixture->writer->writes);
        $this->assertSame('Red', $result->getOutput()['value']);
        $this->assertSame('Blue', $result->getOutput()['previous_value']);
    }

    public function testWithoutAStoreViewTheOneOfTheRunIsChanged(): void
    {
        $fixture = $this->fixture();

        $this->action($fixture)->execute(CatalogFixture::ctx(storeId: 1), ['attribute_code' => 'color', 'value' => 'Red']);

        $this->assertSame(1, $fixture->writer->writes[0][2]);
    }

    public function testAnotherProductCanBeChangedBySku(): void
    {
        $fixture = $this->fixture([new FakeCatalogProduct(7, 'BAG-7')]);

        $result = $this->action($fixture)->execute(
            CatalogFixture::ctx(1, entityType: 'sales_order'),
            ['attribute_code' => 'color', 'value' => 'Red', 'sku' => 'BAG-7']
        );

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['BAG-7'], $fixture->writer->writes[0][0]);
    }

    public function testAnOrderWorkflowNeedsASku(): void
    {
        $fixture = $this->fixture();

        $result = $this->action($fixture)->execute(
            CatalogFixture::ctx(42, entityType: 'sales_order'),
            ['attribute_code' => 'color', 'value' => 'Red']
        );

        $this->assertRefused($fixture, $result, 'Enter a product SKU');
    }

    public function testEveryDeniedAttributeIsRefusedWithoutAWrite(): void
    {
        $denied = CatalogFixture::shippedDenylist();
        foreach (['sku', 'status', 'tier_price', 'custom_layout_update'] as $code) {
            $this->assertTrue(in_array($code, $denied, true), "di.xml must deny {$code}");
        }
        foreach ([...$denied, 'SKU', 'Status'] as $code) {
            $fixture = $this->fixture();
            $result = $this->change($fixture, ['attribute_code' => $code, 'value' => 'x']);
            $this->assertRefused($fixture, $result, 'can\'t change the attribute');
            $this->assertTrue($this->action($fixture)->simulate(CatalogFixture::ctx(), [
                'attribute_code' => $code, 'value' => 'x',
            ])->isFailure());
        }
    }

    public function testAnAttributeCodeIsNeverMoreThanACode(): void
    {
        foreach (['erp-code', 'erp.code', 'erp code', '{{steps.x.attr}}', 'sku;--'] as $bad) {
            $fixture = $this->fixture();
            $this->assertRefused(
                $fixture,
                $this->change($fixture, ['attribute_code' => $bad, 'value' => 'x']),
                'is not an attribute code'
            );
        }
    }

    public function testUnusableInputIsRefusedWithAReason(): void
    {
        $cases = [
            '"Attribute" is empty' => ['value' => 'x'],
            '"New value" is empty' => ['attribute_code' => 'color'],
            '"New value" is empty. ' => ['attribute_code' => 'color', 'value' => ' '],
            'does not exist' => ['attribute_code' => 'nope', 'value' => 'x'],
            'has no option "Rainbow"' => ['attribute_code' => 'color', 'value' => 'Rainbow'],
            'has no attribute "Weight"' => ['attribute_code' => 'weight', 'value' => '3'],
            'no longer exists' => ['attribute_code' => 'color', 'value' => 'Red', 'store_id' => '9'],
            'no product with the SKU "NOPE"' => ['attribute_code' => 'color', 'value' => 'Red', 'sku' => 'NOPE'],
        ];
        foreach ($cases as $message => $config) {
            $fixture = $this->fixture();
            $this->assertRefused($fixture, $this->change($fixture, $config), $message);
        }
    }

    public function testAValueThatMustBeUniqueIsCheckedFirst(): void
    {
        $fixture = new CatalogFixture(
            [new FakeCatalogProduct(attributeSet: ['ean'], valueIsUnique: false)],
            [new FakeAttribute('ean', flags: ['is_unique' => true])]
        );

        $result = $this->change($fixture, ['attribute_code' => 'ean', 'value' => '4006381333931']);

        $this->assertRefused($fixture, $result, 'Another product already has');
    }

    public function testAnAttributeOfAnotherProductTypeIsRefused(): void
    {
        $fixture = new CatalogFixture(
            [new FakeCatalogProduct(type: 'virtual', attributeSet: ['weight'])],
            [new FakeAttribute('weight', 'weight', 'decimal', flags: ['apply_to' => ['simple']])]
        );

        $this->assertRefused(
            $fixture,
            $this->change($fixture, ['attribute_code' => 'weight', 'value' => '3']),
            'has no attribute "Weight"'
        );
    }

    public function testAConfigurableProductHasThePricesOfItsVariants(): void
    {
        $fixture = new CatalogFixture(
            [new FakeCatalogProduct(type: 'configurable', attributeSet: ['price'])],
            [new FakeAttribute('price', 'price', 'decimal')]
        );

        $this->assertRefused(
            $fixture,
            $this->change($fixture, ['attribute_code' => 'price', 'value' => '3']),
            'has the prices of its variants'
        );
    }

    public function testAnAddressNeedsLetters(): void
    {
        $fixture = new CatalogFixture(
            [new FakeCatalogProduct(attributeSet: ['url_key'])],
            [new FakeAttribute('url_key')]
        );

        $this->assertRefused(
            $fixture,
            $this->change($fixture, ['attribute_code' => 'url_key', 'value' => '###']),
            '"###" can\'t be part of an address'
        );
    }

    public function testATemporaryErrorIsRetried(): void
    {
        $fixture = $this->fixture();
        $fixture->writer->error = new \RuntimeException('Lock wait timeout');

        $result = $this->change($fixture, ['attribute_code' => 'color', 'value' => 'Red']);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isRetryable());
        $this->assertSame('The attribute could not be saved: Lock wait timeout', $result->getError());
    }

    public function testTheTestModeShowsTheChangeAndWritesNothing(): void
    {
        $fixture = $this->fixture();

        $result = $this->action($fixture)->simulate(
            CatalogFixture::ctx(),
            ['attribute_code' => 'color', 'value' => 'red']
        );

        $this->assertSame(
            'Set "Color" of product SKU-42 to "Red" for all store views',
            $result->getOutput()['would']
        );
        $this->assertCount(0, $fixture->writer->writes);
    }

    public function testTheAttributeIsPickedFromTheListOfWritableOnes(): void
    {
        $field = $this->action($this->fixture())->getConfigForm()[0];

        $this->assertSame(['source' => 'product_attributes', 'min_chars' => 0], $field['options_search']);
        $this->assertTrue($field['required']);
    }

    private function fixture(array $products = []): CatalogFixture
    {
        return new CatalogFixture(
            [new FakeCatalogProduct(values: ['color' => '49']), ...$products],
            [
                new FakeAttribute('color', 'select', 'int', [49 => 'Blue', 58 => 'Red']),
                new FakeAttribute('weight', 'weight', 'decimal'),
            ]
        );
    }

    private function action(CatalogFixture $fixture): SetAttribute
    {
        return new SetAttribute(
            $fixture->writableAttributes(),
            $fixture->valueParser(),
            $fixture->productTarget(),
            $fixture->storeScope(),
            $fixture->writer
        );
    }

    private function change(CatalogFixture $fixture, array $config): ActionResultInterface
    {
        return $this->action($fixture)->execute(CatalogFixture::ctx(), $config);
    }

    private function assertRefused(CatalogFixture $fixture, ActionResultInterface $result, string $message): void
    {
        $this->assertTrue($result->isFailure(), $message);
        $this->assertFalse($result->isRetryable(), $message);
        $this->assertStringContainsString($message, (string)$result->getError());
        $this->assertCount(0, $fixture->writer->writes);
    }
}
