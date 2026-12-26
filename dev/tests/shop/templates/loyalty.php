<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use MageOS\Loyalty\Model\Points;

return [
    'enough-loyalty-points' => ['answers' => ['points' => '100'], 'try' => function (Shop $shop): void {
        $points = $shop->om->get(Points::class);
        $customer = $shop->customer();
        $customerId = (int) $customer->getId();
        $points->add($customerId, 60, Points::ADJUST, ['comment' => 'Welcome']);
        $shop->deliver();
        $shop->assertNoMail($customer->getEmail(), 'points');

        $order = $shop->order(50, ['customer' => $customer]);
        $shop->invoice($order);
        $balance = $points->getBalance($customerId);
        $shop->assert($balance >= 100, "The invoice brought too few points for this test: $balance");
        $shop->deliver();
        $shop->assertMail($customer->getEmail(), "You have $balance points", 'Hello Jane,');

        // Points that come back are not new, and more points are no news
        $shop->forgetMessages();
        $points->spend($customerId, $balance - 10, Points::SPEND, ['order_number' => 'test']);
        $points->add($customerId, $balance - 10, Points::RETURN, ['order_number' => 'test']);
        $points->add($customerId, 5, Points::ADJUST, ['comment' => 'Thank you']);
        $shop->deliver();
        $shop->assertNoMail($customer->getEmail(), 'points');
    }],
];
