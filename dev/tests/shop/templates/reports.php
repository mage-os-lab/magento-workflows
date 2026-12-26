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
            $shop->assertMail(Shop::TEAM, 'Your week: ', 'Average order: ', 'After refunds: ', 'New customers: ');
            $body = str_replace([',', '$'], '', Mailbox::$mails[0]['text']);
            $read = static function (string $pattern) use ($body, $shop): array {
                $shop->assert(preg_match($pattern, $body, $match) === 1, 'Missing value for ' . $pattern);
                return array_slice($match, 1);
            };
            [$week, $previous] = $read('/^Orders: (\d+) \((\d+)\)/m');
            [$customers] = $read('/^New customers: (\d+)/m');
            [$orders] = $read('/^Processing orders awaiting their first shipment right now: (\d+)/m');
            [$change] = $read('/^Revenue change: (-?[\d.]+)/m');
            [$net] = $read('/^Change after refunds: (-?[\d.]+)/m');
            return [(int) $week, (int) $previous, (int) $customers, (int) $orders, (float) $change, (float) $net];
        };
        [$week, $previous, $customers, $orders, $change, $net] = $report();

        $shop->makeOlder('customer_entity', (int) $shop->customer()->getId(), '2 days');
        $shop->customer(); // Today is outside both periods
        $unshipped = $shop->order(50);
        $shop->invoice($unshipped);
        $partial = $shop->order(20, ['qty' => 2]);
        $shop->invoice($partial);
        $shop->ship($partial, 1);
        $returned = $shop->order(30);
        $shop->invoice($returned);
        $shop->refund($returned);
        $before = $shop->order(40);
        foreach ([[$unshipped, 2], [$partial, 3], [$returned, 4], [$before, 9], [$shop->order(50), 20]] as [$order, $days]) {
            $shop->makeOlder('sales_order', (int) $order->getId(), $days . ' days');
        }

        $difference = $unshipped->getGrandTotal() + $partial->getGrandTotal() - $before->getGrandTotal();
        $expected = [
            $week + 3, $previous + 1, $customers + 1, $orders + 1,
            round($change + $difference + $returned->getGrandTotal(), 2), round($net + $difference, 2),
        ];
        $result = $report();
        $shop->assert($result === $expected, 'Report: ' . json_encode($result) . ', expected ' . json_encode($expected));
    }],
];
