<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

return [
    'abandoned-cart-recovery-coupon' => ['try' => function (Shop $shop): void {
        $stays = $shop->customer();
        $orders = $shop->customer();
        $cheap = $shop->customer();
        $leaves = $shop->customer();
        $noNews = $shop->customer();
        foreach ([$stays, $orders, $cheap, $leaves] as $customer) {
            $shop->subscribe((int) $customer->getId());
        }
        $cart = $shop->cart(80, ['customer' => $stays]);
        $shop->cart(80, ['customer' => $orders]);
        $shop->cart(20, ['customer' => $cheap]);
        $shop->cart(80, ['customer' => $leaves]);
        $shop->cart(80, ['customer' => $noNews]);
        $shop->forgetMessages();
        $shop->detectOld(\MageOS\WorkflowsSales\Model\AbandonedCartDetector::class);
        $shop->assertNoMail($noNews->getEmail(), 'You left something in your cart');
        $shop->assertMail($stays->getEmail(), 'You left something in your cart', 'Hello Jane,', $cart->getAllVisibleItems()[0]->getName(), 'Open my cart: http', '/open-cart/?k=' . $cart->getId() . '-', 'Unsubscribe: http');
        $shop->assertMail($orders->getEmail(), 'You left something in your cart');
        $shop->assertMail($leaves->getEmail(), 'You left something in your cart');
        $shop->assertNoMail($cheap->getEmail(), 'You left something in your cart');

        $shop->unsubscribe((int) $leaves->getId());
        $order = $shop->order(50, ['customer' => $orders]);
        // Magento saves the cart once more after the order
        $shop->sql(
            'UPDATE {quote} SET updated_at = ? WHERE customer_id = ?',
            [(new DateTimeImmutable($order->getCreatedAt() . ' +2 seconds'))->format('Y-m-d H:i:s'), $orders->getId()]
        );
        $before = $shop->couponCount();
        $shop->waitIsOver();
        $shop->assertMail($stays->getEmail(), 'A coupon for your cart', $shop->coupon(), '&code=' . $shop->coupon(), 'Unsubscribe: http');
        $shop->assertNoMail($orders->getEmail(), 'A coupon for your cart');
        $shop->assertNoMail($leaves->getEmail(), 'A coupon for your cart');
        $shop->assertNoMail($noNews->getEmail(), 'A coupon for your cart');
        $shop->assert($shop->couponCount() === $before + 1, 'Only the subscriber with an abandoned cart needs a coupon.');

        // The next cart gets a reminder, but no second coupon
        $shop->order(50, ['customer' => $stays]);
        $shop->cart(80, ['customer' => $stays]);
        $shop->forgetMessages();
        $shop->detectOld(\MageOS\WorkflowsSales\Model\AbandonedCartDetector::class);
        $shop->assertMail($stays->getEmail(), 'You left something in your cart');
        $shop->waitIsOver();
        $shop->assertNoMail($stays->getEmail(), 'A coupon for your cart');
    }],

    'birthday-coupon' => ['try' => function (Shop $shop): void {
        $timezone = $shop->om->get(\Magento\Framework\Stdlib\DateTime\TimezoneInterface::class)->getConfigTimezone();
        $today = new DateTimeImmutable('now', new DateTimeZone($timezone));
        $soon = $shop->customer(['dob' => $today->modify('+7 days')->format('1990-m-d')]);
        $later = $shop->customer(['dob' => $today->modify('+60 days')->format('1990-m-d')]);
        $noNews = $shop->customer(['dob' => $today->modify('+7 days')->format('1990-m-d')]);
        $unknown = $shop->customer();
        foreach ([$soon, $later, $unknown] as $customer) {
            $shop->subscribe((int) $customer->getId());
        }
        $shop->forgetMessages();
        $shop->om->get(\MageOS\WorkflowsCustomer\Model\BirthdayDetector::class)->execute();
        $shop->deliver();
        $shop->assertMail($soon->getEmail(), 'A birthday present for you', 'Hello Jane,', $shop->coupon(), 'Unsubscribe: http', '/newsletter/subscriber/unsubscribe/id/');
        $shop->assertNoMail($noNews->getEmail(), 'birthday');
        $shop->assertNoMail($later->getEmail(), 'birthday');
        $shop->assertNoMail($unknown->getEmail(), 'birthday');
        $shop->assertNewCoupon((int) $soon->getId(), $soon->getEmail(), 'A birthday present for you');
    }],

    'win-back-inactive-customers' => ['try' => function (Shop $shop): void {
        $away = $shop->customer();
        $active = $shop->customer();
        $noNews = $shop->customer();
        foreach ([$away, $active, $noNews] as $customer) {
            $shop->makeOlder('customer_entity', (int) $customer->getId(), '400 days');
            $order = $shop->order(50, ['customer' => $customer]);
            if ($customer !== $active) {
                $shop->makeOlder('sales_order', (int) $order->getId(), '200 days');
            }
        }
        $shop->subscribe((int) $away->getId());
        $shop->subscribe((int) $active->getId());
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertMail($away->getEmail(), 'We miss you', 'Hello Jane,', $shop->coupon(), 'Unsubscribe: http', '/newsletter/subscriber/unsubscribe/id/');
        $shop->assertNoMail($active->getEmail(), 'We miss you');
        $shop->assertNoMail($noNews->getEmail(), 'We miss you');
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertNoMail($away->getEmail(), 'We miss you');
        $shop->assertNewCoupon((int) $away->getId(), $away->getEmail(), 'We miss you');
        // Or the next test in this shop finds them, too
        $shop->sql('UPDATE {newsletter_subscriber} SET subscriber_status = 3 WHERE customer_id = ?', [$away->getId()]);
    }],

    'newsletter-welcome-coupon' => ['try' => function (Shop $shop): void {
        $email = uniqid('news-') . '@example.com';
        $shop->subscribe($email);
        $shop->deliver();
        $shop->assertMail($email, 'Welcome, and a coupon for you', $shop->coupon(), 'Unsubscribe: http', '/newsletter/subscriber/unsubscribe/id/');

        $shop->forgetMessages();
        $subscriber = $shop->om->create(\Magento\Newsletter\Model\Subscriber::class)->loadBySubscriberEmail($email, 1);
        $subscriber->unsubscribe();
        $shop->deliver();
        $shop->subscribe($email);
        $shop->deliver();
        $shop->assertNoMail($email, 'Welcome, and a coupon for you');

        // Where people have to confirm it, the way back leads over "Not Active"
        $before = $shop->couponCount();
        foreach ([3, 2, 1] as $status) {
            $shop->om->create(\Magento\Newsletter\Model\Subscriber::class)->loadBySubscriberEmail($email, 1)
                ->setSubscriberStatus($status)->save();
            $shop->deliver();
        }
        $shop->assertNoMail($email, 'Welcome, and a coupon for you');
        $shop->assert($shop->couponCount() === $before, 'It created a second coupon for the same person.');
    }],

    'wishlist-reminder' => ['try' => function (Shop $shop): void {
        [$first, $second, $soldOut] = [$shop->product(['price' => 40]), $shop->product(['price' => 40]), $shop->product(['price' => 40])];
        [$waits, $orders, $late, $noNews, $leaves, $queued] = array_map(static fn () => $shop->customer(), range(1, 6));
        $add = static function ($customer, $product) use ($shop): void {
            $shop->om->create(\Magento\Wishlist\Model\Wishlist::class)
                ->loadByCustomerId((int) $customer->getId(), true)->addNewItem((int) $product->getId());
        };
        foreach ([$waits, $orders, $late, $leaves, $queued] as $customer) {
            $shop->subscribe((int) $customer->getId());
        }
        $add($waits, $first);
        $add($waits, $soldOut);
        $wishlist = $shop->om->create(\Magento\Wishlist\Model\Wishlist::class)
            ->loadByCustomerId((int) $waits->getId(), true);
        $wishlist->addNewItem((int) $second->getId());
        $wishlist->addNewItem((int) $second->getId()); // Same request
        $add($waits, $second); // Another request
        $add($orders, $first);
        $add($late, $soldOut);
        $add($noNews, $first);
        $add($leaves, $first);
        $add($queued, $first);
        $shop->order(50, ['customer' => $queued]);
        // Order timestamps have second precision. The consumer must start strictly after the order.
        sleep(1);
        $shop->deliver();
        $shop->order(50, ['customer' => $orders]);
        $shop->unsubscribe((int) $leaves->getId());
        $shop->setStock($soldOut, 0);
        $shop->forgetMessages();
        $shop->waitIsOver();
        $shop->assertMail($waits->getEmail(), 'Still on your wish list', 'Hello Jane,', $first->getName(), $second->getName(), 'Open my wish list: ', '/wishlist/', 'nsubscribe');
        $shop->assert(!str_contains((string) json_encode(Mailbox::$mails), $soldOut->getName()), 'It lists a product that is sold out.');
        foreach ([$orders, $late, $noNews, $leaves, $queued] as $customer) {
            $shop->assertNoMail($customer->getEmail(), 'Still on your wish list');
        }
    }],

    'wishlist-sale' => ['try' => function (Shop $shop): void {
        $product = $shop->product(['price' => 60]);
        $other = $shop->product(['price' => 60]);
        $soldOut = $shop->product(['price' => 60]);
        [$wants, $noNews, $wantsOther] = [$shop->customer(), $shop->customer(), $shop->customer()];
        $add = static function ($customer, $product) use ($shop): void {
            $shop->om->create(\Magento\Wishlist\Model\Wishlist::class)
                ->loadByCustomerId((int) $customer->getId(), true)->addNewItem($product);
        };
        $add($wants, $product);
        $add($wants, $soldOut);
        $add($noNews, $product);
        $add($wantsOther, $other);
        $shop->subscribe((int) $wants->getId());
        $shop->subscribe((int) $wantsOther->getId());
        $shop->setStock($soldOut, 0);
        $shop->deliver();
        $shop->forgetMessages();
        foreach ([$product, $soldOut] as $onSale) {
            $shop->saveProduct($shop->loadProduct((int) $onSale->getId())->setSpecialPrice(45));
        }
        $shop->saveProduct($shop->loadProduct((int) $other->getId())->setPrice(50));
        $shop->deliver();
        $shop->assertMail($wants->getEmail(), 'On sale now: ' . $product->getName(), 'Hello Jane,', 'Price now: $45.00', 'Show me the product: ', '/' . $product->getUrlKey() . '.html', 'Unsubscribe: http');
        $shop->assertNoMail($wants->getEmail(), 'On sale now: ' . $soldOut->getName());
        $shop->assertNoMail($noNews->getEmail(), 'On sale now');
        $shop->assertNoMail($wantsOther->getEmail(), 'On sale now');

        // Cheaper still, but the same sale
        $shop->forgetMessages();
        $shop->saveProduct($shop->loadProduct((int) $product->getId())->setSpecialPrice(40));
        $shop->deliver();
        $shop->assertNoMail($wants->getEmail(), 'On sale now');
    }],
];
