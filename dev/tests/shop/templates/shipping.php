<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'email-tracking-number' => ['try' => function (Shop $shop): void {
        $with = $shop->order(50);
        $without = $shop->order(50);
        $shipment = $shop->ship($with);
        $shop->ship($without);
        $shop->deliver();
        $shop->forgetMessages();
        $shop->addTracking($shipment, 'TRACK123', 'Parcel Service');
        $shop->deliver();
        $shop->assertMail($with->getCustomerEmail(), $with->getIncrementId() . ' is on its way', 'Hello Jane,', 'Tracking number: TRACK123 (Parcel Service)');
        $shop->assertNoMail($without->getCustomerEmail(), 'is on its way');
    }],

    'paid-orders-not-shipped' => ['try' => function (Shop $shop): void {
        $open = $shop->order(50);
        $new = $shop->order(50);
        $shipped = $shop->order(50);
        foreach ([$open, $shipped] as $order) {
            $shop->makeOlder('sales_order', (int) $order->getId(), '3 days');
        }
        foreach ([$open, $new, $shipped] as $order) {
            $shop->invoice($order);
        }
        $shop->ship($shipped);
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'Orders to ship: ', "{$open->getIncrementId()} | Jane | Doe | \$55.00 | ");
        $text = Mailbox::$mails[0]['text'];
        $shop->assert(!str_contains($text, $new->getIncrementId()) && !str_contains($text, $shipped->getIncrementId()), 'The list has the wrong orders: ' . $text);
        $shop->ship($open);
        $shop->forgetMessages();
        if ($shop->number("SELECT COUNT(*) FROM {sales_order} WHERE status = 'processing' AND created_at < ?", [$shop->ago('2 days')]) === 0) {
            $shop->runSchedule();
            $shop->assertNoMail(Shop::TEAM, '');
        }
    }],

    'new-orders-list' => ['try' => function (Shop $shop): void {
        $old = $shop->order(50);
        $new = $shop->order(50);
        $shop->makeOlder('sales_order', (int) $old->getId(), '2 days');
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'New orders: ', "{$new->getIncrementId()} | Jane | Doe | ", ' × Test Product');
        $shop->assert(!str_contains(Mailbox::$mails[0]['text'], $old->getIncrementId()), 'The list has an order from two days ago.');
    }],

    'orders-on-hold-reminder' => ['try' => function (Shop $shop): void {
        $old = $shop->order(50);
        $new = $shop->order(50);
        foreach ([$old, $new] as $order) {
            $shop->reload($order)->hold()->save();
        }
        $shop->makeOlder('sales_order', (int) $old->getId(), '2 days', 'updated_at');
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'Orders on hold: ', "{$old->getIncrementId()} | Jane | Doe | \$55.00 | ");
        $shop->assert(!str_contains(Mailbox::$mails[0]['text'], $new->getIncrementId()), 'The list has an order from today.');
    }],

    'order-stuck-in-processing-escalation' => ['try' => function (Shop $shop): void {
        $stuck = $shop->order(50);
        $shipped = $shop->order(50);
        $pending = $shop->order(50);
        $shop->deliver();
        $shop->invoice($stuck);
        $shop->invoice($shipped);
        $shop->deliver();
        $shop->ship($shipped);
        $shop->deliver();
        $shop->waitIsOver();
        $shop->assertNotice("Order {$stuck->getIncrementId()} is stuck in processing");
        $shop->assertComment($stuck, 'This order has been in processing for too long.');
        $shop->assertNoNotice("Order {$shipped->getIncrementId()} is stuck");
        $shop->assertNoNotice("Order {$pending->getIncrementId()} is stuck");
    }],
];
