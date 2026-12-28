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
        // An order paid by card is in processing from the start, without a change of its status
        [$stuck, $noted, $new, $shipped, $pending] = array_map(static fn (): Magento\Sales\Model\Order => $shop->order(50), range(1, 5));
        foreach ([$stuck, $noted, $new, $shipped] as $order) {
            $shop->invoice($order);
        }
        $shop->ship($shipped);
        foreach ([$stuck, $noted, $shipped, $pending] as $order) {
            $shop->makeOlder('sales_order', (int) $order->getId(), '121 hours');
        }
        $shop->makeOlder('sales_order', (int) $new->getId(), '119 hours');
        $shop->reload($noted)->addCommentToStatusHistory('Check the packing slip.')->save();
        $shop->runSchedule();
        $shop->assertNotice("Order {$stuck->getIncrementId()} is stuck in processing");
        $shop->assertNotice("Order {$noted->getIncrementId()} is stuck in processing");
        $shop->assertComment($stuck, 'This order has been in processing for too long.');
        foreach ([$new, $shipped, $pending] as $order) {
            $shop->assertNoNotice("Order {$order->getIncrementId()} is stuck");
        }
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertNoNotice("Order {$stuck->getIncrementId()} is stuck");
        $shop->assertNoNotice("Order {$noted->getIncrementId()} is stuck");
    }],
];
