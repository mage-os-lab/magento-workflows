<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\View;

use MageOS\Tags\Plugin\GridCollectionPlugin;
use PHPUnit\Framework\TestCase;

/**
 * With the name "tags" the column took the place of an attribute "tags" that a shop already had
 */
class GridColumnTest extends TestCase
{
    public function testTheColumnHasANameOfItsOwn(): void
    {
        $module = dirname(__DIR__, 3);
        foreach (['sales_order_grid', 'customer_listing', 'product_listing'] as $list) {
            $xml = simplexml_load_file("$module/view/adminhtml/ui_component/$list.xml");
            $names = [...$xml->xpath('//column/@name'), ...$xml->xpath('//filterSelect/@name'), ...$xml->xpath('//dataScope')];
            $this->assertSame(array_fill(0, 3, 'mageos_tags'), array_map('strval', $names), $list);
        }
        $filters = simplexml_load_file("$module/etc/adminhtml/di.xml")
            ->xpath('type[@name="Magento\Catalog\Ui\DataProvider\Product\ProductDataProvider"]//item/@name');
        $this->assertSame(['mageos_tags', 'mageos_tags'], array_map('strval', $filters));
        $this->assertSame('mageos_tags', GridCollectionPlugin::FIELD);
    }
}
