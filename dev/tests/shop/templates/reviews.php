<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'post-purchase-review-request' => ['try' => function (Shop $shop): void {
        $kept = $shop->order(50);
        $refunded = $shop->order(50);
        $open = $shop->order(50);
        foreach ([$kept, $refunded] as $order) {
            $shop->invoice($order);
            $shop->ship($order);
        }
        $shop->deliver();
        $shop->refund($refunded);
        $shop->forgetMessages();
        $shop->waitIsOver();
        $shop->assertMail($kept->getCustomerEmail(), 'How do you like your order?', 'Hello Jane,', 'Test Product');
        $shop->assertNoMail($refunded->getCustomerEmail(), 'How do you like your order?');
        $shop->assertNoMail($open->getCustomerEmail(), 'How do you like your order?');
    }],

    'product-review-triage' => ['try' => function (Shop $shop): void {
        $product = $shop->product();
        $happy = $shop->customer();
        $soSo = $shop->customer();
        $approve = static function ($review) use ($shop): void {
            $shop->om->create(\Magento\Review\Model\Review::class)->load($review->getId())->setStatusId(1)->save();
            $shop->deliver();
        };
        $shop->forgetMessages();
        $great = $shop->review($product, 5, (int) $happy->getId(), 'Great.');
        $shop->deliver();
        $shop->assertNoMail($happy->getEmail(), 'Thank you for your review');
        $approve($great);
        $approve($shop->review($product, 3, (int) $soSo->getId(), 'So-so.'));
        $shop->assertMail($happy->getEmail(), 'Thank you for your review', 'Hello Jane,', $product->getName(), $shop->coupon());
        $shop->assertNoMail($soSo->getEmail(), 'Thank you for your review');

        $shop->forgetMessages();
        $before = $shop->couponCount();
        $approve($shop->review($shop->product(), 5, (int) $happy->getId(), 'Great again, where is my coupon?'));
        $approve($shop->review($product, 5, 0, 'Great, says a visitor.'));
        $shop->assertNoMail($happy->getEmail(), 'Thank you for your review');
        $shop->assert($shop->couponCount() === $before, 'It created a coupon twice, or for a visitor. ' . $shop->failure());
    }],

    'publish-good-reviews' => ['try' => function (Shop $shop): void {
        $product = $shop->product();
        $customer = (int) $shop->customer()->getId();
        $good = $shop->review($product, 5, $customer, 'Great.');
        $bad = $shop->review($product, 2, $customer, 'Not great.');
        $visitor = $shop->review($product, 5, 0, 'Buy cheap watches.');
        $shop->deliver();
        $status = static fn ($review): int => $shop->number('SELECT status_id FROM {review} WHERE review_id = ?', [$review->getId()]);
        $shop->assert($status($good) === 1, 'The good review is not approved. ' . $shop->failure());
        $shop->assert($status($bad) === 2, 'It approved a bad review.');
        $shop->assert($status($visitor) === 2, 'It approved the review of a visitor without an account.');
    }],

    'bad-review-email' => ['try' => function (Shop $shop): void {
        $product = $shop->product();
        $customer = $shop->customer();
        $shop->forgetMessages();
        $shop->review($product, 1, (int) $customer->getId(), 'It broke after a day.');
        $shop->review($product, 4, (int) $customer->getId(), 'Good.');
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, '1-star review for ' . $product->getName(), 'It broke after a day.', $customer->getEmail());
        $shop->assertNoMail(Shop::TEAM, '4-star');
        $shop->forgetMessages();
        $shop->review($product, 2, 0, 'Too small.');
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, '2-star review', 'Too small.', 'written without an account');
    }],
];
