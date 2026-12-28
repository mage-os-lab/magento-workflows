<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'new-customer-welcome-series' => ['try' => function (Shop $shop): void {
        $browses = $shop->customer();
        $orders = $shop->customer();
        $leaves = $shop->customer();
        $noNews = $shop->customer();
        foreach ([$browses, $orders, $leaves] as $customer) {
            $shop->subscribe((int) $customer->getId());
        }
        $shop->deliver();
        $shop->assertNoMail($noNews->getEmail(), 'Welcome to our shop');
        $shop->assertMail($browses->getEmail(), 'Welcome to our shop', 'Hello Jane,', 'Unsubscribe: http');
        $shop->assertMail($orders->getEmail(), 'Welcome to our shop');
        $shop->assertMail($leaves->getEmail(), 'Welcome to our shop');
        $shop->unsubscribe((int) $leaves->getId());
        $shop->order(50, ['customer' => $orders]);
        $before = $shop->couponCount();
        $shop->waitIsOver();
        $shop->assertMail($browses->getEmail(), 'A coupon for your first order', $shop->coupon(), 'Unsubscribe: http');
        $shop->assertNoMail($orders->getEmail(), 'A coupon for your first order');
        $shop->assertNoMail($leaves->getEmail(), 'A coupon for your first order');
        $shop->assertNoMail($noNews->getEmail(), 'A coupon for your first order');
        $shop->assert($shop->couponCount() === $before + 1, 'Only the subscriber without an order needs a coupon.');
        $shop->assertNewCoupon((int) $browses->getId(), $browses->getEmail(), 'A coupon for your first order');
    }],

    'vip-auto-group-assignment' => [
        'answers' => fn (Shop $shop): array => ['vip_group_id' => (string) $shop->customerGroup()],
        'try' => function (Shop $shop): void {
            $best = $shop->customer();
            $reader = $shop->customer();
            $usual = $shop->customer();
            $wholesale = $shop->customer(['group_id' => 2]);
            $shop->subscribe((int) $reader->getId());
            $shop->order(1500, ['customer' => $best]);
            $shop->order(1500, ['customer' => $reader]);
            $shop->order(50, ['customer' => $usual]);
            $shop->order(1500, ['customer' => $wholesale]);
            $shop->forgetMessages();
            $shop->runSchedule();
            $group = static fn ($customer): int => (int) $shop->loadCustomer((int) $customer->getId())->getGroupId();
            $shop->assert($group($best) === $shop->customerGroup(), 'The best customer is still in group ' . $group($best) . '. ' . $shop->failure());
            $shop->assert($group($usual) === 1 && $group($wholesale) === 2, 'It moved the wrong customers.');
            $shop->assertMail($best->getEmail(), 'Thank you for your loyalty', 'Hello Jane,');
            $shop->assertMail($reader->getEmail(), 'Thank you for your loyalty', 'Unsubscribe from our newsletter: http');
            foreach (Mailbox::$mails as $mail) {
                $shop->assert(
                    $mail['to'] === $reader->getEmail() || !str_contains($mail['text'], 'nsubscribe'),
                    'Somebody without the newsletter can unsubscribe from it.'
                );
            }
            $shop->assertNoMail($wholesale->getEmail(), 'Thank you for your loyalty');
        },
    ],

    'vip-order-notification' => [
        'answers' => fn (Shop $shop): array => ['vip_group_id' => (string) $shop->customerGroup()],
        'try' => function (Shop $shop): void {
            $vip = $shop->order(50, ['customer' => $shop->customer(['group_id' => $shop->customerGroup()])]);
            $usual = $shop->order(50, ['customer' => $shop->customer()]);
            $shop->deliver();
            $shop->assertNotice('VIP order ' . $vip->getIncrementId(), 'Jane Doe has placed an order for $55.00.');
            $shop->assertComment($vip, 'VIP customer. Please pack this order first.');
            $shop->assertNoNotice($usual->getIncrementId());
        },
    ],

    'loyal-customer-thank-you' => ['answers' => ['order_number' => '2'], 'try' => function (Shop $shop): void {
        $customer = $shop->customer();
        $noNews = $shop->customer();
        $shop->subscribe((int) $customer->getId());
        $shop->order(50, ['customer' => $customer]);
        $shop->order(50, ['customer' => $noNews]);
        $shop->deliver();
        $shop->assertNoMail($customer->getEmail(), 'Thank you for your loyalty');
        $before = $shop->couponCount();
        $second = $shop->order(50, ['customer' => $customer]);
        $shop->order(50, ['customer' => $noNews]);
        $shop->deliver();
        $shop->assertNoMail($noNews->getEmail(), 'Thank you for your loyalty');
        $shop->assert($shop->couponCount() === $before + 1, 'Only the subscriber should get a coupon.');
        $shop->assertMail($customer->getEmail(), 'Thank you for your loyalty', 'You have just placed order number 2 with us.', $shop->coupon(), 'Unsubscribe: http');
        // Another second order after the first one was canceled brings no second code
        $shop->forgetMessages();
        $shop->reload($second)->cancel()->save();
        $shop->order(50, ['customer' => $customer]);
        $shop->deliver();
        $shop->assertNoMail($customer->getEmail(), 'Thank you for your loyalty');
        $shop->assert($shop->couponCount() === $before + 1, 'It created a second coupon for the same person.');
        $shop->order(50, ['customer' => $customer]);
        $guest = $shop->order(50);
        $shop->deliver();
        $shop->assertNoMail($customer->getEmail(), 'Thank you for your loyalty');
        $shop->assertNoMail($guest->getCustomerEmail(), 'Thank you for your loyalty');

        // A guest can subscribe without creating a customer account.
        $address = $guest->getCustomerEmail();
        $shop->subscribe($address);
        $shop->order(50, ['email' => $address]);
        $shop->deliver();
        $shop->assertMail($address, 'Thank you for your loyalty', 'Unsubscribe: http');
    }],

    'refund-follow-up' => ['try' => function (Shop $shop): void {
        $refunded = $shop->order(50);
        $kept = $shop->order(50);
        $shop->invoice($refunded);
        $shop->invoice($kept);
        $shop->refund($refunded);
        $shop->deliver();
        $shop->assertNoMail($refunded->getCustomerEmail(), 'Your refund');
        $shop->waitIsOver();
        $shop->assertMail($refunded->getCustomerEmail(), 'Your refund for order ' . $refunded->getIncrementId(), 'Hello Jane,', 'We have refunded $55.00 for your order');
        $shop->assertNoMail($kept->getCustomerEmail(), 'Your refund');
    }],

    'guest-order-registration-invite' => ['try' => function (Shop $shop): void {
        $first = $shop->order(50);
        $guest = $shop->order(50, ['email' => $first->getCustomerEmail()]);
        $joins = $shop->order(50);
        $known = $shop->order(50, ['customer' => $shop->customer()]);
        $shop->deliver();
        $shop->customer(['email' => $joins->getCustomerEmail()]);
        $shop->waitIsOver();
        $shop->assertMail($guest->getCustomerEmail(), 'Order faster next time', 'Hello Jane,', $guest->getIncrementId());
        $shop->assertNoMail($joins->getCustomerEmail(), 'Order faster next time');
        $shop->assertNoMail($known->getCustomerEmail(), 'Order faster next time');
    }],

    'new-business-customer-alert' => ['try' => function (Shop $shop): void {
        $business = $shop->customer(['taxvat' => 'DE123456789', 'lastname' => 'Trader']);
        $shop->customer(['lastname' => 'Private']);
        $shop->deliver();
        $shop->assertMail(Shop::TEAM, 'New business customer: Jane Trader', $business->getEmail(), 'VAT number: DE123456789');
        $shop->assertNoMail(Shop::TEAM, 'Private');
    }],
];
