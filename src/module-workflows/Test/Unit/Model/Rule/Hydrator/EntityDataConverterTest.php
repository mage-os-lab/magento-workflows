<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Rule\Hydrator;

use Magento\Framework\Api\ExtensibleDataObjectConverter;
use Magento\Framework\DataObject;
use MageOS\Workflows\Model\Rule\Hydrator\EntityDataConverter;
use PHPUnit\Framework\TestCase;

class EntityDataConverterTest extends TestCase
{
    public function testAProductWithoutAnImageHasNoImage(): void
    {
        $converter = new EntityDataConverter(new class extends ExtensibleDataObjectConverter {
            public function __construct()
            {
            }
        });

        $this->assertSame(
            ['sku' => 'A', 'image' => null, 'thumbnail' => '/a.jpg', 'items' => [['image' => null]]],
            $converter->toFlatArray(new DataObject([
                'sku' => 'A',
                'image' => 'no_selection',
                'thumbnail' => '/a.jpg',
                'items' => [new DataObject(['image' => 'no_selection'])],
            ]), DataObject::class)
        );
    }
}
