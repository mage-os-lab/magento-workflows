<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

$tags = static fn (Shop $shop): \MageOS\Tags\Api\TagManagementInterface
    => $shop->om->get(\MageOS\Tags\Api\TagManagementInterface::class);
$assertTags = static function (Shop $shop, string $type, object $record, array $expected) use ($tags): void {
    $id = (int) ($type === 'order' ? $record->getEntityId() : $record->getId());
    $found = $tags($shop)->getList($type, $id);
    // The shop may already know a tag in another spelling
    $shop->assert(array_map('mb_strtolower', $found) === array_map('mb_strtolower', $expected), sprintf(
        'The %s has the tags "%s" instead of "%s". %s',
        $type,
        implode(', ', $found),
        implode(', ', $expected),
        $shop->failure()
    ));
};

return [
    'tag-repeat-buyers' => ['try' => function (Shop $shop) use ($assertTags): void {
        $customer = $shop->customer();
        $shop->order(50, ['customer' => $customer]);
        $guest = $shop->order(50);
        $shop->deliver();
        $assertTags($shop, 'customer', $customer, []);
        $shop->order(50, ['customer' => $customer]);
        $shop->deliver();
        $assertTags($shop, 'customer', $customer, ['Repeat buyer']);
        $assertTags($shop, 'order', $guest, []);
    }],

    'tag-best-customers' => ['answers' => ['amount' => '300'], 'try' => function (Shop $shop) use ($assertTags): void {
        $customer = $shop->customer();
        $shop->order(200, ['customer' => $customer]);
        $shop->deliver();
        $assertTags($shop, 'customer', $customer, []);
        $shop->order(200, ['customer' => $customer]);
        $shop->deliver();
        $assertTags($shop, 'customer', $customer, ['VIP']);
    }],

    'mark-vip-orders' => ['try' => function (Shop $shop) use ($tags, $assertTags): void {
        $vip = $shop->customer();
        $tags($shop)->add('customer', (int) $vip->getId(), ['Newsletter', 'vip']);
        $marked = $shop->order(50, ['customer' => $vip]);
        $usual = $shop->order(50, ['customer' => $shop->customer()]);
        $guest = $shop->order(50);
        $shop->deliver();
        $assertTags($shop, 'order', $marked, ['VIP']);
        $shop->assertNotice('VIP order ' . $marked->getIncrementId(), 'Jane Doe has placed an order for $55.00.');
        $assertTags($shop, 'order', $usual, []);
        $assertTags($shop, 'order', $guest, []);
        $shop->assertNoNotice($usual->getIncrementId());
    }],

    'tag-new-customers' => ['try' => function (Shop $shop) use ($tags, $assertTags): void {
        $customer = $shop->customer();
        $shop->deliver();
        $assertTags($shop, 'customer', $customer, ['New customer']);
        $tags($shop)->add('customer', (int) $customer->getId(), ['Something else']);
        $shop->waitIsOver();
        $assertTags($shop, 'customer', $customer, ['Something else']);
    }],

    'tag-wholesale-orders' => [
        'answers' => fn (Shop $shop): array => ['group_id' => (string) $shop->customerGroup()],
        'try' => function (Shop $shop) use ($assertTags): void {
            $wholesale = $shop->order(50, ['customer' => $shop->customer(['group_id' => $shop->customerGroup()])]);
            $usual = $shop->order(50, ['customer' => $shop->customer()]);
            $shop->deliver();
            $assertTags($shop, 'order', $wholesale, ['Wholesale']);
            $assertTags($shop, 'order', $usual, []);
        },
    ],

    'tag-orders-with-certain-products' => [
        'answers' => ['skus' => 'vase-1, tag-test-' . getmypid()],
        'try' => function (Shop $shop) use ($assertTags): void {
            $vase = $shop->product(['sku' => 'tag-test-' . getmypid()]);
            $fragile = $shop->order(50, ['product' => $vase]);
            $usual = $shop->order(50);
            $shop->deliver();
            $assertTags($shop, 'order', $fragile, ['Fragile']);
            $assertTags($shop, 'order', $usual, []);
            $shop->deleteProduct($vase);
        },
    ],

    'tag-large-orders' => ['try' => function (Shop $shop) use ($assertTags): void {
        $large = $shop->order(1000);
        $small = $shop->order(50);
        $shop->deliver();
        $assertTags($shop, 'order', $large, ['Large order']);
        $assertTags($shop, 'order', $small, []);
    }],

    'hold-orders-by-tag' => ['try' => function (Shop $shop) use ($tags): void {
        $stopped = $shop->order(50);
        $other = $shop->order(50);
        $shop->deliver();
        $tags($shop)->add('order', (int) $stopped->getEntityId(), ['stop']);
        $tags($shop)->add('order', (int) $other->getEntityId(), ['Gift wrap']);
        $shop->deliver();
        $shop->assertStatus($stopped, 'holded');
        $shop->assertStatus($other, 'pending');
    }],

    'remove-order-tag-later' => ['try' => function (Shop $shop) use ($tags, $assertTags): void {
        $order = $shop->order(50);
        $tags($shop)->add('order', (int) $order->getEntityId(), ['Call back', 'Gift wrap']);
        $shop->deliver();
        $assertTags($shop, 'order', $order, ['Call back', 'Gift wrap']);
        $shop->waitIsOver();
        $assertTags($shop, 'order', $order, ['Gift wrap']);
    }],
];
