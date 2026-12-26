<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Model\Option;

use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory as ProductAttributeCollectionFactory;
use MageOS\WorkflowsCatalog\Model\Option\ProductAttributeOptionSource;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeAttribute;
use PHPUnit\Framework\TestCase;

/**
 * The attribute picker offers exactly what the actions accept.
 */
class ProductAttributeOptionSourceTest extends TestCase
{
    public function testTheLabelCarriesNameAndCode(): void
    {
        $source = $this->source([new FakeAttribute('color')]);

        $this->assertSame('product_attributes', $source->getCode());
        $this->assertSame([['value' => 'color', 'label' => 'Color (color)']], $source->fetch());
    }

    public function testRefusedAttributesAreNotOffered(): void
    {
        $attributes = [
            new FakeAttribute('color'),
            new FakeAttribute('SKU'),
            new FakeAttribute('created_at', 'date', 'static'),
            new FakeAttribute('image', 'media_image'),
            new FakeAttribute('links_exist', 'text', 'int', flags: ['is_visible' => false]),
        ];
        foreach (CatalogFixture::shippedDenylist() as $code) {
            $attributes[] = new FakeAttribute($code);
        }

        $this->assertSame(['color'], array_column($this->source($attributes)->all(), 'value'));
    }

    public function testSearchLooksAtNameAndCode(): void
    {
        $source = $this->source([new FakeAttribute('color'), new FakeAttribute('manufacturer')]);

        $this->assertSame('color', $source->fetch('COLO')[0]['value']);
        $this->assertSame([], $source->fetch('no_such_attribute'));
    }

    public function testSearchResultsAreCappedWhileAllStaysComplete(): void
    {
        $attributes = [];
        for ($i = 0; $i < 120; $i++) {
            $attributes[] = new FakeAttribute('attr_' . $i);
        }

        $this->assertCount(50, $this->source($attributes)->fetch());
        $this->assertCount(120, $this->source($attributes)->all());
        $this->assertTrue($this->source($attributes)->hasValue('attr_119'));
    }

    /**
     * @param FakeAttribute[] $attributes
     */
    private function source(array $attributes): ProductAttributeOptionSource
    {
        $factory = new class($attributes) extends ProductAttributeCollectionFactory {
            public function __construct(private readonly array $rows)
            {
            }

            public function create(array $data = [])
            {
                return $this->rows;
            }
        };
        return new ProductAttributeOptionSource($factory, (new CatalogFixture())->writableAttributes());
    }
}
