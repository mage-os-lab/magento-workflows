<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'high-value-order-fraud-hold' => ['try' => function (Shop $shop): void {
        $small = $shop->order(900);
        $large = $shop->order(1500);
        $released = $shop->order(1600);
        $shop->deliver();
        $shop->assertStatus($small, 'pending');
        $shop->assertStatus($large, 'holded');
        $shop->assertComment($large, 'Waiting for the fraud check');
        $shop->assert(count(Internet::$requests) === 2, 'The fraud service was not asked twice, but ' . count(Internet::$requests) . ' times.');
        $sent = [];
        foreach (Internet::$requests as $request) {
            $shop->assert($request['signed'], 'The request is not signed.');
            $sent += array_column([json_decode($request['body'], true)], null, 'order');
        }
        $total = $sent[$large->getIncrementId()]['total'] ?? 0;
        $shop->assert((float) $total === (float) $large->getGrandTotal(), 'The fraud service got ' . json_encode($sent));

        $shop->reload($released)->unhold()->save();
        $shop->deliver();
        $shop->waitIsOver();
        $shop->assertNotice('Order ' . $large->getIncrementId() . ' is still on hold', 'The order for ' . Shop::price($large->getGrandTotal()));
        $shop->assertNoNotice('Order ' . $released->getIncrementId());
    }],

    'email-large-orders' => [
        'answers' => ['amount' => '650.50', 'email' => 'desk@example.com'],
        'try' => function (Shop $shop): void {
            // A virtual product keeps shipping out of these one-cent differences.
            $orders = [];
            foreach ([650.49, 650.50, 650.51] as $total) {
                $product = $shop->product(['type_id' => 'virtual', 'price' => $total]);
                $order = $shop->order($total, ['product' => $product]);
                $shop->assert((float) $order->getGrandTotal() === $total, 'Unexpected test order total.');
                $orders[] = $order;
            }
            $shop->deliver();

            foreach ($orders as $order) {
                $shop->assertStatus($order, 'pending');
                $shop->assertNoMail($order->getCustomerEmail(), 'Large order');
            }
            $above = $orders[2];
            $shop->assertMail(
                'desk@example.com',
                'Large order',
                'Large order ' . $above->getIncrementId(),
                'The order total is ' . Shop::price($above->getGrandTotal()),
                'Open the order'
            );
        },
    ],

    'hold-large-orders' => ['try' => function (Shop $shop): void {
        $small = $shop->order(400);
        $large = $shop->order(900);
        // $10 in yen, the limit is in the currency of the shop
        $yen = $shop->order(5);
        $shop->sql(
            "UPDATE {sales_order} SET grand_total = 1500, order_currency_code = 'JPY' WHERE entity_id = ?",
            [$yen->getId()]
        );
        $shop->deliver();
        $shop->assertStatus($small, 'pending');
        $shop->assertStatus($yen, 'pending');
        $shop->assertStatus($large, 'holded');
        $shop->assertMail(
            Shop::TEAM,
            'Please check order ' . $large->getIncrementId(),
            'Order ' . $large->getIncrementId() . ' for ' . Shop::price($large->getGrandTotal()) . ' is on hold.',
            'Jane Doe, ' . $large->getCustomerEmail(),
            ' × Test Product',
            'Total | ' . Shop::price($large->getGrandTotal()),
            'Open the order'
        );
        $shop->assertNoMail(Shop::TEAM, $small->getIncrementId());
    }],

    'approve-large-orders' => ['try' => function (Shop $shop): void {
        $small = $shop->order(900);
        [$good, $bad, $late, $forgotten] = array_map(static fn (): Magento\Sales\Model\Order => $shop->order(1500), range(1, 4));
        $shop->deliver();
        $shop->assertStatus($small, 'pending');
        foreach ([$good, $bad, $late, $forgotten] as $order) {
            $shop->assertStatus($order, 'holded');
            $shop->assertMail(Shop::TEAM, 'Process order ' . $order->getIncrementId() . ' for ' . Shop::price($order->getGrandTotal()));
        }

        $shop->decide($good, true);
        $shop->assertStatus($good, 'pending');
        $shop->assertNoMail($good->getCustomerEmail(), 'canceled');

        $shop->decide($bad, false, 'We only sell two of these per customer.');
        $shop->assertStatus($bad, 'canceled');
        $shop->assertMail(
            $bad->getCustomerEmail(),
            'We have canceled your order ' . $bad->getIncrementId(),
            'Hello Jane,',
            'We only sell two of these per customer.'
        );

        $shop->forgetMessages();
        $shop->remindOfDecisions();
        $shop->assertMail(Shop::TEAM, 'Process order ' . $late->getIncrementId() . ' for', 'Reminder');
        $shop->assertNoMail(Shop::TEAM, $bad->getIncrementId());
        $shop->decide($late, false, 'The address does not exist.');
        $shop->assertStatus($late, 'canceled');
        $shop->assertMail($late->getCustomerEmail(), 'We have canceled your order', 'The address does not exist.');

        $shop->waitIsOver();
        $shop->assertStatus($forgotten, 'holded');
        $shop->assertNotice('Order ' . $forgotten->getIncrementId() . ' still waits for a decision');
    }],

    'hold-large-first-orders' => ['try' => function (Shop $shop): void {
        $known = uniqid('known-') . '@example.com';
        $shop->order(20, ['email' => $known]);
        $second = $shop->order(800, ['email' => $known]);
        $small = $shop->order(100);
        $first = $shop->order(800);
        // Placed before the queue has delivered the first one
        $again = $shop->order(800, ['email' => $first->getCustomerEmail()]);
        $shop->deliver();
        $shop->assertStatus($second, 'pending');
        $shop->assertStatus($small, 'pending');
        $shop->assertStatus($first, 'holded');
        $shop->assertStatus($again, 'pending');
        $shop->assertMail(Shop::TEAM, 'Please check order ' . $first->getIncrementId(), 'Jane Doe', '10115 Berlin, Germany', 'Check / Money order');
    }],

    'check-different-countries' => ['try' => function (Shop $shop): void {
        $same = $shop->order(200);
        $cheap = $shop->order(20, ['shipping' => ['country_id' => 'FR', 'postcode' => '75001', 'city' => 'Paris']]);
        $other = $shop->order(200, ['shipping' => ['country_id' => 'FR', 'postcode' => '75001', 'city' => 'Paris']]);
        $shop->deliver();
        $shop->assertStatus($same, 'pending');
        $shop->assertStatus($cheap, 'pending');
        $shop->assertStatus($other, 'holded');
        $shop->assertMail(Shop::TEAM, 'Please check order ' . $other->getIncrementId(), '10115 Berlin, Germany', '75001 Paris, France');
    }],

    'many-orders-in-a-short-time' => ['try' => function (Shop $shop): void {
        $email = uniqid('many-') . '@example.com';
        $older = $shop->order(50, ['email' => $email]);
        $shop->makeOlder('sales_order', (int) $older->getId(), '3 hours');
        $first = $shop->order(50, ['email' => $email]);
        $second = $shop->order(50, ['email' => $email]);
        $shop->deliver();
        $shop->assertStatus($second, 'pending');
        $third = $shop->order(50, ['email' => $email]);
        $shop->deliver();
        $shop->assertStatus($first, 'pending');
        $shop->assertStatus($third, 'holded');
        $shop->assertMail(Shop::TEAM, '3 orders from ' . $email, $first->getIncrementId(), $second->getIncrementId(), $third->getIncrementId());
    }],

    'suspected-fraud-alert' => ['try' => function (Shop $shop): void {
        $normal = $shop->order(50);
        $fraud = $shop->order(50);
        $shop->deliver();
        $shop->reload($normal)->hold()->save();
        $order = $shop->reload($fraud);
        $order->setState('payment_review')->setStatus('fraud')->save();
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, 'Suspected fraud: order ' . $fraud->getIncrementId(), 'Jane Doe');
        $shop->assertNoMail(Shop::TEAM, $normal->getIncrementId());
    }],

    'large-discount-alert' => ['try' => function (Shop $shop): void {
        $half = uniqid('HALF');
        $tenth = uniqid('TENTH');
        foreach ([$half => 50, $tenth => 10] as $code => $percent) {
            $shop->cartPriceRule(['name' => $code, 'coupon_code' => $code, 'use_auto_generation' => 0, 'discount_amount' => $percent]);
        }
        $none = $shop->order(100);
        $usual = $shop->order(100, ['coupon' => $tenth]);
        $large = $shop->order(100, ['coupon' => $half]);
        // 35% off a price with 19% tax: the discount contains the tax, the subtotal doesn't
        $taxed = $shop->order(100);
        $shop->sql(
            'UPDATE {sales_order} SET discount_amount = -41.65, discount_tax_compensation_amount = 6.65 WHERE entity_id = ?',
            [$taxed->getId()]
        );
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, '50% discount on order ' . $large->getIncrementId(), '50% off', 'Discount | -$', 'Coupon code: ' . $half);
        $shop->assertNoMail(Shop::TEAM, $usual->getIncrementId());
        $shop->assertNoMail(Shop::TEAM, $none->getIncrementId());
        $shop->assertNoMail(Shop::TEAM, $taxed->getIncrementId());
    }],
];
