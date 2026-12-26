<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

/** The products the browser tests order: php products.php <shop folder> */
require $argv[1] . '/app/bootstrap.php';
require __DIR__ . '/Shop.php';

$shop = new Shop();
foreach (['table' => 200, 'candle' => 20] as $sku => $price) {
    if (!$shop->om->get(\Magento\Catalog\Model\ResourceModel\Product::class)->getIdBySku($sku)) {
        $shop->product(['sku' => $sku, 'name' => ucfirst($sku), 'url_key' => $sku, 'price' => $price]);
    }
}
