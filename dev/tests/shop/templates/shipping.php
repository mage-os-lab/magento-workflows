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
        $partial = $shop->order(50, ['qty' => 2]);
        $unpaid = $shop->order(50);
        foreach ([$open, $shipped, $partial, $unpaid] as $order) {
            $shop->makeOlder('sales_order', (int) $order->getId(), '3 days');
        }
        foreach ([$open, $new, $shipped, $partial] as $order) {
            $shop->invoice($order);
        }
        $shop->invoice($unpaid, false);
        $shop->ship($shipped);
        $shop->ship($partial, 1);
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'Orders to ship: ', "{$open->getIncrementId()} | ");
        $text = Mailbox::$mails[0]['text'];
        foreach ([$new, $shipped, $partial, $unpaid] as $excluded) {
            $shop->assert(!str_contains($text, $excluded->getIncrementId()), 'The list has the wrong orders: ' . $text);
        }
        $shop->assert(!str_contains($text, 'Jane'), 'The list should only include order numbers and dates.');
        $shop->ship($open);
        $shop->forgetMessages();
        if ($shop->number(
            "SELECT COUNT(*) FROM {sales_order} o WHERE state = 'processing' AND created_at < ?"
            . " AND COALESCE(base_total_due, base_grand_total - COALESCE(base_total_paid, 0)) < 0.0001"
            . " AND NOT EXISTS (SELECT 1 FROM {sales_shipment} s WHERE s.order_id = o.entity_id)",
            [$shop->ago('2 days')]
        ) === 0) {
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
