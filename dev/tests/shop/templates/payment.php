<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'remind-unpaid-orders' => ['try' => function (Shop $shop): void {
        $new = $shop->order(50);
        $old = $shop->order(50);
        $veryOld = $shop->order(50);
        $paid = $shop->order(50);
        $shop->makeOlder('sales_order', (int) $old->getId(), '5 days');
        $shop->makeOlder('sales_order', (int) $veryOld->getId(), '90 days');
        $shop->makeOlder('sales_order', (int) $paid->getId(), '5 days');
        $shop->invoice($paid);
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertComment($old, 'The customer got a payment reminder.');
        $shop->assertMail($old->getCustomerEmail(), $old->getIncrementId());
        foreach ([$new, $veryOld, $paid] as $order) {
            $shop->assertNoMail($order->getCustomerEmail(), $order->getIncrementId());
        }
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertNoMail($old->getCustomerEmail(), $old->getIncrementId());
    }],

    'unpaid-order-cleanup-sweep' => ['try' => function (Shop $shop): void {
        $new = $shop->order(50);
        $old = $shop->order(50);
        $paid = $shop->order(50);
        $shop->makeOlder('sales_order', (int) $new->getId(), '167 hours');
        $shop->makeOlder('sales_order', (int) $old->getId(), '169 hours');
        $shop->makeOlder('sales_order', (int) $paid->getId(), '169 hours');
        $shop->invoice($paid);
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertStatus($new, 'pending');
        $shop->assertStatus($paid, 'processing');
        $shop->assertStatus($old, 'canceled');
        $shop->assertComment($old, 'Not paid within 168 hours.');
        $shop->assertMail($old->getCustomerEmail(), 'Update to your', 'so we have canceled your order');
        $shop->assertNoMail($new->getCustomerEmail(), '');
    }],

    'b2b-net-terms-payment-reminder' => ['try' => function (Shop $shop): void {
        $open = $shop->order(50);
        $later = $shop->order(50);
        $paid = $shop->order(50);
        $shop->deliver();
        $shop->invoice($open, false);
        $invoice = $shop->invoice($later, false);
        $shop->invoice($paid);
        $shop->deliver();
        $shop->forgetMessages();
        $shop->assert($shop->runs((int) $open->getId()) === 'waiting', 'It does not wait: ' . $shop->runs((int) $open->getId()));
        $shop->assert($shop->runs((int) $paid->getId()) !== 'waiting', 'It waits for a paid order.');

        $order = $shop->reload($later);
        $invoice = $order->getInvoiceCollection()->getFirstItem();
        $invoice->setOrder($order)->pay();
        $shop->om->create(\Magento\Framework\DB\Transaction::class)->addObject($invoice)->addObject($order)->save();
        $shop->waitIsOver();
        $shop->assertMail($open->getCustomerEmail(), $open->getIncrementId(), 'Your invoice is due soon.');
        $shop->assertNoMail($later->getCustomerEmail(), $later->getIncrementId());
        $shop->assertNoMail($paid->getCustomerEmail(), $paid->getIncrementId());
    }],

    'overdue-invoice-follow-up' => ['try' => function (Shop $shop): void {
        $new = $shop->order(50);
        $old = $shop->order(50);
        $shop->invoice($new, false);
        $invoice = $shop->invoice($old, false);
        $shop->makeOlder('sales_invoice', (int) $invoice->getId(), '15 days');
        $shop->forgetMessages();
        $shop->detectOld(\MageOS\WorkflowsSales\Model\UnpaidInvoiceDetector::class);
        $shop->assertMail($old->getCustomerEmail(), $old->getIncrementId(), 'Your payment is overdue.');
        $shop->assertMail(Shop::TEAM, 'Invoice ' . $invoice->getIncrementId() . ' is overdue', 'open for 15 days', 'Open amount: ' . Shop::price($old->getGrandTotal()));
        $shop->assertNoMail($new->getCustomerEmail(), $new->getIncrementId());
    }],

    'confirm-bank-transfer' => ['try' => function (Shop $shop): void {
        $paid = $shop->order(50);
        $open = $shop->order(50);
        $shop->deliver();
        $shop->invoice($paid);
        $shop->invoice($open, false);
        $shop->deliver();
        $shop->assertMail($paid->getCustomerEmail(), 'We have received your payment', 'Hello Jane,', $paid->getIncrementId());
        $shop->assertNoMail($open->getCustomerEmail(), 'We have received your payment');
    }],
];
