<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'daily-sales-report' => ['try' => function (Shop $shop): void {
        $report = static function () use ($shop): array {
            $shop->forgetMessages();
            $shop->runSchedule();
            $shop->assertMail(Shop::TEAM, 'Your sales yesterday: ', 'Average order: ');
            preg_match('/^Orders: ([\d,]+)\s+Revenue: \$([\d,.]+)/m', Mailbox::$mails[0]['text'], $numbers);
            return [(int) $numbers[1], (float) str_replace(',', '', $numbers[2])];
        };
        [$orders, $turnover] = $report();
        $large = $shop->order(95000);
        $canceled = $shop->order(70);
        $today = $shop->order(96000);
        $shop->makeOlder('sales_order', (int) $large->getId(), '1 day');
        $shop->makeOlder('sales_order', (int) $canceled->getId(), '1 day');
        $shop->reload($canceled)->cancel()->save();
        $result = $report();
        $shop->assert($result === [$orders + 1, round($turnover + $large->getGrandTotal(), 2)], 'The report says ' . json_encode($result) . ", before it was $orders and $turnover.");
        $shop->assertMail(Shop::TEAM, 'Your sales yesterday: ', $large->getIncrementId() . ' | Jane | Doe | ' . Shop::price($large->getGrandTotal()));
        foreach ([$canceled, $today] as $order) {
            $shop->assert(!str_contains(Mailbox::$mails[0]['text'], $order->getIncrementId()), 'It lists a canceled order, or one from today.');
        }
    }],

    'weekly-sales-report' => ['try' => function (Shop $shop): void {
        $report = static function () use ($shop): array {
            $shop->forgetMessages();
            $shop->runSchedule();
            $shop->assertMail(Shop::TEAM, 'Your week: ', 'Average order: ', 'New customers: ', 'Orders to ship: ');
            preg_match('/^Orders: ([\d,]+) \(([\d,]+)\)/m', Mailbox::$mails[0]['text'], $orders);
            return [(int) $orders[1], (int) $orders[2]];
        };
        [$week, $before] = $report();
        foreach (['2 days', '3 days', '9 days', '20 days'] as $age) {
            $shop->makeOlder('sales_order', (int) $shop->order(50)->getId(), $age);
        }
        $result = $report();
        $shop->assert($result === [$week + 2, $before + 1], 'The report says ' . json_encode($result) . ", before it was $week and $before.");
    }],
];
