<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use Magento\Sales\Model\Order;
use MageOS\RMA\Api\RMARepositoryInterface;
use MageOS\RMA\Api\RmaManagementInterface;

/** A customer asks for a return of the first item of an order */
$return = static function (Shop $shop, Order $order, string $reason = 'no_longer_needed'): int {
    $item = array_values($order->getAllVisibleItems())[0];
    return (int) $shop->om->get(RmaManagementInterface::class)->createRma(
        $order,
        null,
        $order->getCustomerEmail(),
        'Jane Doe',
        $shop->number('SELECT entity_id FROM {rma_reason} WHERE code = ?', [$reason]),
        $shop->number("SELECT entity_id FROM {rma_resolution_type} WHERE code = 'return'"),
        [$item->getId() => ['qty_requested' => 1, 'condition_id' => null]]
    )->getEntityId();
};
$status = static fn (Shop $shop, int $returnId): string => (string) $shop->value(
    'SELECT code FROM {rma_status} s JOIN {rma_entity} r ON r.status_id = s.entity_id WHERE r.entity_id = ?',
    [$returnId]
);
$setStatus = static function (Shop $shop, int $returnId, string $code): void {
    $repository = $shop->om->get(RMARepositoryInterface::class);
    $repository->save($repository->get($returnId)->setStatusId(
        $shop->number('SELECT entity_id FROM {rma_status} WHERE code = ?', [$code])
    ));
};
$number = static fn (Shop $shop, int $returnId): string => (string) $shop->value(
    'SELECT increment_id FROM {rma_entity} WHERE entity_id = ?',
    [$returnId]
);

return [
    'approve-returns-by-reason' => [
        'answers' => ['reason' => 'defective'],
        'try' => function (Shop $shop) use ($return, $status): void {
            $broken = $return($shop, $shop->order(), 'defective');
            $unwanted = $return($shop, $shop->order());
            $shop->deliver();
            $shop->assert($status($shop, $broken) === 'approved', 'The return was not approved. ' . $shop->failure());
            $shop->assert($status($shop, $unwanted) === 'new_request', 'It approved a return with another reason.');
            $comment = $shop->value('SELECT comment FROM {rma_comment} WHERE rma_id = ? AND is_visible_to_customer = 1', [$broken]);
            $shop->assert(str_contains((string) $comment, 'Your return is approved'), 'The customer sees no comment.');
        },
    ],

    'customers-who-return-a-lot' => [
        'answers' => ['return_count' => '2'],
        'try' => function (Shop $shop) use ($return, $number): void {
            $email = uniqid('returns-') . '@example.com';
            $old = $return($shop, $shop->order(50, ['email' => $email]));
            $shop->makeOlder('rma_entity', $old, '7 months');
            $first = $return($shop, $shop->order(50, ['email' => $email]), 'defective');
            $return($shop, $shop->order());
            $shop->deliver();
            $shop->assertNoMail(Shop::TEAM, 'returns from');
            $second = $return($shop, $shop->order(50, ['email' => $email]));
            $shop->deliver();
            $shop->assertMail(
                Shop::TEAM,
                '2 returns from ' . $email,
                $number($shop, $first),
                $number($shop, $second),
                'Defective',
                'New Request'
            );
        },
    ],

    'open-returns-reminder' => ['try' => function (Shop $shop) use ($return, $setStatus, $number): void {
        $waiting = $return($shop, $shop->order());
        $new = $return($shop, $shop->order());
        $answered = $return($shop, $shop->order());
        $setStatus($shop, $answered, 'approved');
        foreach ([$waiting, $answered] as $returnId) {
            $shop->makeOlder('rma_entity', $returnId, '3 days');
        }
        $shop->forgetMessages();
        $shop->runSchedule();
        $shop->assertMail(Shop::TEAM, 'Open returns: ', $number($shop, $waiting) . ' | Jane Doe | ', 'No Longer Needed');
        $text = implode(array_column(Mailbox::$mails, 'text'));
        foreach ([$new, $answered] as $returnId) {
            $shop->assert(!str_contains($text, $number($shop, $returnId)), 'It lists a return that is not waiting.');
        }
    }],

    'returned-items-arrived' => ['try' => function (Shop $shop) use ($return, $setStatus, $number): void {
        $order = $shop->order();
        $arrived = $return($shop, $order);
        $setStatus($shop, $arrived, 'approved');
        $shop->deliver();
        $shop->assertNoMail(Shop::TEAM, 'has arrived');
        $setStatus($shop, $arrived, 'received_by_admin');
        $shop->deliver();
        $item = array_values($order->getAllVisibleItems())[0];
        $shop->assertMail(
            Shop::TEAM,
            'Return ' . $number($shop, $arrived) . ' has arrived',
            '1 × ' . $item->getName() . ' (' . $item->getSku() . ')',
            'Reason: No Longer Needed',
            'The customer wants: Return',
            'Order: ' . $order->getIncrementId() . ', $55.00'
        );
    }],
];
