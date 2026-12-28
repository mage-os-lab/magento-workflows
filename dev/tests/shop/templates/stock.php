<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'low-stock-email' => ['answers' => ['threshold' => '10'], 'try' => function (Shop $shop): void {
        $low = $shop->product(['qty' => 20]);
        $enough = $shop->product(['qty' => 20]);
        $shop->detectStockChanges();
        $shop->setStock($low, 8);
        $shop->setStock($enough, 12);
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, 'Low stock: ' . $low->getName(), 'Left: 8', $low->getSku(), '(before: 20)');
        $shop->assertNoMail(Shop::TEAM, $enough->getName());
        $shop->forgetMessages();
        $shop->setStock($low, 3);
        $shop->deliver();
        $shop->assertNoMail(Shop::TEAM, $low->getName());
    }],

    'weekly-reorder-list' => ['answers' => ['quantity' => '7'], 'try' => function (Shop $shop): void {
        $low = $shop->product(['qty' => 7]);
        $empty = $shop->product(['qty' => 0]);
        $enough = $shop->product(['qty' => 8]);
        $off = $shop->product(['qty' => 1, 'status' => 2]);
        $uncounted = $shop->product(['stock_data' => ['use_config_manage_stock' => 0, 'manage_stock' => 0, 'qty' => 0]]);
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'Products to reorder: ', "7 | {$low->getName()} | {$low->getSku()}", "0 | {$empty->getName()}");
        $text = Mailbox::$mails[0]['text'];
        $shop->assert(!str_contains($text, $enough->getSku()), 'The list has a product with enough stock: ' . $text);
        $shop->assert(!str_contains($text, $off->getSku()), 'The list has a disabled product: ' . $text);
        $shop->assert(!str_contains($text, $uncounted->getSku()), 'The list has a product without a counted stock: ' . $text);
        $shop->assert(strpos($text, $empty->getSku()) < strpos($text, $low->getSku()), 'The emptiest is not first: ' . $text);
    }],

    'stock-threshold-supplier-webhook' => ['try' => function (Shop $shop): void {
        $low = $shop->product(['qty' => 20, 'name' => 'Chair "Oslo"']);
        $enough = $shop->product(['qty' => 20]);
        $shop->detectStockChanges();
        $shop->setStock($low, 2);
        $shop->setStock($enough, 12);
        $shop->deliver();
        $shop->assert(count(Internet::$requests) === 1, 'The supplier got ' . count(Internet::$requests) . ' messages.');
        $request = Internet::$requests[0];
        $shop->assert($request['signed'], 'The request is not signed.');
        $expected = ['sku' => $low->getSku(), 'name' => 'Chair "Oslo"', 'quantity' => 2];
        $shop->assert(json_decode($request['body'], true) == $expected, 'The supplier got ' . $request['body']);
        $shop->assertNotice('Reordered: Chair "Oslo"', $low->getSku() . ' is down to 2');
    }],

    'sold-out-products-category' => [
        'answers' => fn (Shop $shop): array => ['category_id' => (string) $shop->category('Bestsellers')->getId()],
        'try' => function (Shop $shop): void {
            $bestsellers = $shop->number('SELECT MAX(entity_id) FROM {catalog_category_entity}');
            $other = (int) $shop->category('Chairs')->getId();
            $sold = $shop->product(['qty' => 5, 'category_ids' => [$bestsellers, $other]]);
            $elsewhere = $shop->product(['qty' => 5, 'category_ids' => [$other]]);
            $shop->detectStockChanges();
            $categories = static function ($product) use ($shop): array {
                $ids = array_map('intval', $shop->loadProduct((int) $product->getId())->getCategoryIds());
                sort($ids);
                return $ids;
            };
            $shop->setStock($sold, 0);
            $shop->setStock($elsewhere, 0);
            $shop->deliver();
            $shop->assert($categories($sold) === [$other], 'Categories: ' . implode(',', $categories($sold)) . ' ' . $shop->failure());
            $shop->setStock($sold, 10);
            $shop->setStock($elsewhere, 10);
            $shop->deliver();
            $shop->assert($categories($sold) === [$bestsellers, $other], 'It did not return: ' . implode(',', $categories($sold)) . ' ' . $shop->failure());
            $shop->assert($categories($elsewhere) === [$other], 'It moved a product that was never in the category.');
        },
    ],
];
