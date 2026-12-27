<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Model\Attribute;

use Magento\Framework\Exception\LocalizedException;
use MageOS\WorkflowsCatalog\Model\Attribute\ValueParser;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeAttribute;
use PHPUnit\Framework\TestCase;

class ValueParserTest extends TestCase
{
    public function testValuesBecomeWhatTheAttributeStores(): void
    {
        $sizes = new FakeAttribute('size', 'select', 'int', [36 => 'S', 170 => '36']);
        $materials = new FakeAttribute('material', 'multiselect', 'text', [1 => 'Cotton', 2 => 'Wool', 3 => 'Silk, raw']);
        $cases = [
            [$sizes, 's', '36'],
            [$sizes, '36', '170'], // the size 36, not the option with the ID 36
            [$sizes, '170', '170'],
            [$materials, 'wool, Cotton', '2,1'],
            [$materials, 'Silk, raw', '3'],
            [$materials, 'Wool,Wool,', '2'],
            [new FakeAttribute('sale', 'boolean', 'int'), 'Yes', 1],
            [new FakeAttribute('sale', 'boolean', 'int'), '0', 0],
            [new FakeAttribute('price', 'price', 'decimal'), '12.50', 12.5],
            [new FakeAttribute('stock', 'text', 'int'), '12', 12],
            [new FakeAttribute('note', 'textarea', 'text'), ' Hello ', 'Hello'],
            [new FakeAttribute('new_from', 'date', 'datetime'), '2026-12-24', '2026-12-24'],
        ];
        foreach ($cases as [$attribute, $value, $stored]) {
            $this->assertSame($stored, $this->parser()->parse($attribute, $value, 0));
        }
    }

    public function testWhatMagentoWouldStoreAsZeroIsRefused(): void
    {
        $cases = [
            '"Price" needs a number' => [new FakeAttribute('price', 'price', 'decimal'), 'twelve'],
            'needs a number like 12.50, not "12,50"' => [new FakeAttribute('price', 'price', 'decimal'), '12,50'],
            'too big: 1e30' => [new FakeAttribute('price', 'price', 'decimal'), '1e30'],
            'too big: 1e999' => [new FakeAttribute('weight', 'weight', 'decimal'), '1e999'],
            'too big: 3000000000' => [new FakeAttribute('stock', 'text', 'int'), '3000000000'],
            'can\'t be negative' => [new FakeAttribute('price', 'price', 'decimal'), '-1'],
            'needs a number like 12, not "1.5"' => [new FakeAttribute('stock', 'text', 'int'), '1.5'],
            'Possible: Blue, Red' => [new FakeAttribute('color', 'select', 'int', [1 => 'Blue', 2 => 'Red']), 'Pink'],
            'has no option "Pink"' => [new FakeAttribute('color', 'multiselect', 'text', [1 => 'Blue']), 'Blue,Pink'],
            'is Yes or No' => [new FakeAttribute('sale', 'boolean', 'int'), 'maybe'],
            'is not a date' => [new FakeAttribute('new_from', 'date', 'datetime'), '24.12.2026'],
            'too long' => [new FakeAttribute('name'), str_repeat('x', 256)],
        ];
        foreach ($cases as $message => [$attribute, $value]) {
            try {
                $this->parser()->parse($attribute, $value, 0);
                $refused = '';
            } catch (LocalizedException $e) {
                $refused = $e->getMessage();
            }
            $this->assertStringContainsString($message, $refused);
        }
    }

    public function testStoredValuesReadLikeInTheAdmin(): void
    {
        $materials = new FakeAttribute('material', 'multiselect', 'text', [1 => 'Cotton', 2 => 'Wool']);

        $this->assertSame('Wool, Cotton, 9', $this->parser()->format($materials, '2,1,9'));
        $this->assertSame('No', $this->parser()->format(new FakeAttribute('sale', 'boolean', 'int'), '0'));
        $this->assertSame('Text', $this->parser()->format(new FakeAttribute('note'), 'Text'));
        $this->assertSame('', $this->parser()->format(new FakeAttribute('note'), null));
    }

    private function parser(): ValueParser
    {
        return (new CatalogFixture())->valueParser();
    }
}
