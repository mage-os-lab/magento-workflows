<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'incomplete-products-list' => ['try' => function (Shop $shop): void {
        $noImage = $shop->product(['image' => 'no_selection']);
        $noText = $shop->product(['description' => '']);
        $free = $shop->product(['price' => 0]);
        $good = $shop->product();
        $hidden = $shop->product(['image' => 'no_selection', 'visibility' => 1]);
        $off = $shop->product(['image' => 'no_selection', 'status' => 2]);
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'Products that need your attention');
        $text = str_replace("\r", '', Mailbox::$mails[0]['text']);
        [, $images, $descriptions, $prices] = preg_split('/No (?:image|description|price):/', $text) + ['', '', '', ''];
        $shop->assert(str_contains($images, $noImage->getSku()), 'The product without an image is missing: ' . $text);
        $shop->assert(str_contains($descriptions, $noText->getSku()), 'The product without a description is missing: ' . $text);
        $shop->assert(str_contains($prices, $free->getSku()), 'The product without a price is missing: ' . $text);
        foreach ([$good, $hidden, $off] as $product) {
            $shop->assert(!str_contains($text, $product->getSku()), 'It lists ' . $product->getSku() . ': ' . $text);
        }
    }],

    'unfinished-products-offline' => ['try' => function (Shop $shop): void {
        $noImage = $shop->product(['status' => 2, 'image' => 'no_selection']);
        $noPrice = $shop->product(['status' => 2, 'price' => 0]);
        $good = $shop->product(['status' => 2]);
        $shop->deliver();
        $shop->forgetMessages();
        foreach ([$noImage, $noPrice, $good] as $product) {
            $shop->saveProduct($shop->loadProduct((int) $product->getId())->setStatus(1));
        }
        $shop->deliver();
        $status = static fn ($product): int => (int) $shop->loadProduct((int) $product->getId())->getStatus();
        $shop->assert($status($noImage) === 2, 'The product without an image is still enabled. ' . $shop->failure());
        $shop->assert($status($noPrice) === 2, 'The product without a price is still enabled. ' . $shop->failure());
        $shop->assert($status($good) === 1, 'It disabled a complete product.');
        $shop->assertNotice($noImage->getName() . ' is not finished', $noImage->getSku());
        $shop->assertNoNotice($good->getName());
    }],

    'price-change-check' => ['try' => function (Shop $shop): void {
        $typo = $shop->product(['price' => 100]);
        $usual = $shop->product(['price' => 100]);
        $shop->saveProduct($shop->loadProduct((int) $typo->getId())->setPrice(10));
        $shop->saveProduct($shop->loadProduct((int) $usual->getId())->setPrice(90));
        $special = $shop->product(['price' => 100]);
        $shop->saveProduct($shop->loadProduct((int) $special->getId())->setSpecialPrice(5));
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, 'Price changed by 90%: ' . $typo->getName(), 'Before: $100.00', 'Now: $10.00');
        $shop->assertMail(Shop::TEAM, 'Price changed by 95%: ' . $special->getName(), 'Before: $100.00', 'Now: $5.00');
        $shop->assertNoMail(Shop::TEAM, $usual->getName());
    }],

    'sales-ending-soon' => ['try' => function (Shop $shop): void {
        $day = static fn (string $time): string => (new DateTimeImmutable($time))->format('Y-m-d');
        $soon = $shop->product(['special_price' => 9, 'special_from_date' => $day('-5 days'), 'special_to_date' => $day('+2 days')]);
        $later = $shop->product(['special_price' => 9, 'special_from_date' => $day('-5 days'), 'special_to_date' => $day('+20 days')]);
        $over = $shop->product(['special_price' => 9, 'special_from_date' => $day('-9 days'), 'special_to_date' => $day('-5 days')]);
        $soonRule = uniqid('Summer sale ');
        $laterRule = uniqid('Winter sale ');
        $shop->cartPriceRule(['name' => $soonRule, 'to_date' => $day('+1 day')]);
        $shop->cartPriceRule(['name' => $laterRule, 'to_date' => $day('+20 days')]);
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'Sales that end soon', "{$soon->getSku()} | \$9.00 | " . Shop::day('+2 days'), "$soonRule | " . Shop::day('+1 day'));
        foreach ([$later->getSku(), $over->getSku(), $laterRule] as $wrong) {
            $shop->assert(!str_contains(Mailbox::$mails[0]['text'], $wrong), "The list has $wrong: " . Mailbox::$mails[0]['text']);
        }
    }],

    'remove-expired-sale-prices' => ['try' => function (Shop $shop): void {
        $day = static fn (string $time): string => (new DateTimeImmutable($time))->format('Y-m-d');
        $over = $shop->product(['special_price' => 9, 'special_from_date' => $day('-9 days'), 'special_to_date' => $day('-3 days')]);
        $runs = $shop->product(['special_price' => 9, 'special_from_date' => $day('-9 days'), 'special_to_date' => $day('+3 days')]);
        $endless = $shop->product(['special_price' => 9, 'special_from_date' => $day('-9 days')]);
        $shop->runSchedule();
        $price = static fn ($product): mixed => $shop->loadProduct((int) $product->getId())->getSpecialPrice();
        $shop->assert($price($over) === null, 'The old special price is still there. ' . $shop->failure());
        $shop->assert($shop->loadProduct((int) $over->getId())->getSpecialToDate() === null, 'The old end date is still there.');
        $shop->assert((float) $price($runs) === 9.0 && (float) $price($endless) === 9.0, 'It removed a special price that still counts.');
    }],
];
