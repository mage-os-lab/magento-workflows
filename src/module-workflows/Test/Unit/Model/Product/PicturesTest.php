<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Product;

use MageOS\Workflows\Model\Product\Pictures;
use PHPUnit\Framework\TestCase;

class PicturesTest extends TestCase
{
    public function testOnlyLinkedVariantsCanReplaceThePictureOfAConfigurableProduct(): void
    {
        $pictures = new class extends Pictures {
            public function __construct()
            {
            }

            public function getUrls(array $productIds, int $storeId = 0): array
            {
                return [1 => 'shirt.jpg', 2 => 'blue-shirt.jpg', 3 => 'hat.jpg'];
            }
        };
        $items = $pictures->addToItems([
            ['product_type' => 'configurable', 'product_id' => 1, 'item_id' => 10],
            ['product_type' => 'configurable', 'product_id' => 1],
            ['product_type' => 'simple', 'product_id' => 3],
        ], 1, [
            ['parent_item_id' => null, 'product_id' => 1],
            ['parent_item_id' => 10, 'product_id' => 2],
            ['parent_item_id' => null, 'product_id' => 3],
        ]);

        $this->assertSame(['blue-shirt.jpg', 'shirt.jpg', 'hat.jpg'], array_column($items, 'image_url'));
    }
}
