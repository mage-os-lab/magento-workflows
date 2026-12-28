<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'gift-card-for-large-orders' => ['try' => function (Shop $shop): void {
        $small = $shop->order(100);
        $large = $shop->order(300);
        $canceled = $shop->order(300);
        $unpaid = $shop->order(300);
        $refunded = $shop->order(300);
        $partly = $shop->order(300, ['qty' => 2]);
        foreach ([$small, $large, $refunded, $partly] as $paid) {
            $shop->invoice($paid);
        }
        $shop->deliver();
        $cards = static fn ($order): int => $shop->number(
            'SELECT COUNT(*) FROM {mageos_giftcard} WHERE recipient_email = ? AND balance = 10',
            [$order->getCustomerEmail()]
        );
        $shop->assert($cards($large) === 0, 'The gift card came too early.');
        $canceled->cancel()->save();
        $shop->refund($refunded);
        $shop->refund($partly, 1);
        $shop->waitIsOver();
        $shop->assert($cards($large) === 1, 'There is no gift card. ' . $shop->failure());
        foreach (['small' => $small, 'canceled' => $canceled, 'unpaid' => $unpaid, 'refunded' => $refunded, 'partly refunded' => $partly] as $what => $order) {
            $shop->assert($cards($order) === 0, "The customer of the $what order got a gift card.");
        }
        $code = (string) $shop->value('SELECT code FROM {mageos_giftcard} ORDER BY giftcard_id DESC LIMIT 1');
        $shop->assert(
            $shop->number('SELECT COUNT(*) FROM {mageos_workflow_execution_step} WHERE result LIKE ?', ["%$code%"]) === 0,
            'The run shows the code of the gift card.'
        );
    }],
];
