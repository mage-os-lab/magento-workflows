<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Connection\ServiceAnswer;
use MageOS\Workflows\Model\Connection\ServiceClient;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsAi\Test\Unit\Stub\ProviderStub;
use MageOS\WorkflowsGoogleSheets\Test\Unit\Stub\GoogleStub;

// Nobody has an account at Slack, Google or an AI provider just for this test
$services = [ServiceClient::class => GoogleStub::class];
$ai = [Provider::class => ProviderStub::class];

$slack = static function (Shop $shop): array {
    $shop->om->get(ServiceClient::class)->answers = [
        'conversations.list' => new ServiceAnswer(200, ['ok' => true, 'channels' => [['id' => 'C0123', 'name' => 'orders']]]),
        'slack.com' => new ServiceAnswer(200, ['ok' => true]),
    ];
    $shop->om->get(ConnectionStore::class)->save('Test team', 'slack', 'xoxb-test');
    return ['channel' => 'Test team/C0123'];
};
$messages = static function (Shop $shop): array {
    $client = $shop->om->get(ServiceClient::class);
    $messages = [];
    foreach ($client->requests as $request) {
        if (str_ends_with($request['url'], 'chat.postMessage')) {
            $messages[] = json_decode($request['body'], true);
        }
    }
    $client->requests = [];
    return $messages;
};
$google = static function (Shop $shop): array {
    $shop->om->get(ServiceClient::class)->answers = [];
    $shop->om->get(ConnectionStore::class)->save('Test account', 'google_sheets', GoogleStub::key());
    return ['sheet' => 'Test account/' . GoogleStub::FILE . '/7'];
};
$rows = static function (Shop $shop): array {
    $client = $shop->om->get(ServiceClient::class);
    $rows = [];
    foreach ($client->added as $added) {
        foreach ($added['rows'] as $row) {
            $rows[] = array_map(
                static fn (array $cell): mixed => array_values($cell['userEnteredValue'] ?? [''])[0],
                $row['values']
            );
        }
    }
    $client->added = [];
    return $rows;
};

return [
    'slack-large-orders' => [
        'doubles' => $services,
        'answers' => fn (Shop $shop): array => ['min_total' => '500'] + $slack($shop),
        'try' => function (Shop $shop) use ($messages): void {
            $large = $shop->order(4000);
            $shop->order(400);
            $shop->deliver();
            $sent = $messages($shop);
            $shop->assert(count($sent) === 1, count($sent) . ' messages instead of one. ' . $shop->failure());
            $total = number_format((float) $large->getGrandTotal(), 2);
            $text = "Large order {$large->getIncrementId()}: *\${$total}*\nJane Doe\nProducts: 1";
            $shop->assert($sent[0]['text'] === $text, 'It says: ' . $sent[0]['text']);
            $shop->assert($sent[0]['channel'] === 'C0123', 'It went to ' . $sent[0]['channel']);
            $button = end($sent[0]['blocks'])['elements'][0]['url'];
            $shop->assert(str_contains($button, '/order_id/' . $large->getId()), 'The button opens ' . $button);
        },
    ],

    'slack-sold-out-products' => ['doubles' => $services, 'answers' => $slack, 'try' => function (Shop $shop) use ($messages): void {
        $empty = $shop->product(['qty' => 5]);
        $low = $shop->product(['qty' => 5]);
        $shop->detectStockChanges();
        $shop->setStock($empty, 0);
        $shop->setStock($low, 1);
        $shop->deliver();
        $texts = array_column($messages($shop), 'text');
        $expected = "Sold out: *{$empty->getName()}* ({$empty->getSku()})";
        $shop->assert($texts === [$expected], 'Sent: ' . implode(' | ', $texts) . $shop->failure());
    }],

    'slack-daily-sales' => ['doubles' => $services, 'answers' => $slack, 'try' => function (Shop $shop) use ($messages): void {
        $order = $shop->order(75000);
        $shop->makeOlder('sales_order', (int) $order->getId(), '1 day');
        $shop->runSchedule();
        $sent = $messages($shop);
        $shop->assert(count($sent) === 1, count($sent) . ' messages instead of one. ' . $shop->failure());
        $isRight = preg_match('/^\*Yesterday: \$([\d,.]+)\*\nOrders: [1-9]\d*\nAverage order: \$[\d,.]+\nProducts sold: [1-9]\d*$/', $sent[0]['text'], $turnover);
        $shop->assert($isRight === 1 && (float) str_replace(',', '', $turnover[1]) >= (float) $order->getGrandTotal(), 'It says: ' . $sent[0]['text']);
    }],

    'google-sheet-orders' => ['doubles' => $services, 'answers' => $google, 'try' => function (Shop $shop) use ($rows): void {
        $order = $shop->order(50);
        $shop->deliver();
        $added = $rows($shop);
        $shop->assert(count($added) === 2, count($added) . ' rows instead of names and one order. ' . $shop->failure());
        $shop->assert($added[0] === ['Order', 'Date', 'Country', 'Products', 'Coupon code', 'Total', 'Currency'], 'Names: ' . json_encode($added[0]));
        [$number, $date, $country, $products, $coupon, $total, $currency] = $added[1];
        $shop->assert($number === $order->getIncrementId(), 'The number of the order is ' . json_encode($number));
        $shop->assert(preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d$/', $date) === 1, 'The date is ' . $date);
        $shop->assert([$country, $products, $coupon, $currency] === ['DE', 1, '', 'USD'], 'The row is ' . json_encode($added[1]));
        $shop->assert((float) $total === (float) $order->getGrandTotal(), 'The total is ' . $total);
    }],

    'google-sheet-refunds' => ['doubles' => $services, 'answers' => $google, 'try' => function (Shop $shop) use ($rows): void {
        $order = $shop->order(50);
        $shop->invoice($order);
        $shop->deliver();
        $shop->assert($rows($shop) === [], 'It added a row without a refund.');
        $shop->refund($order);
        $shop->deliver();
        $added = $rows($shop);
        $shop->assert(count($added) === 2, count($added) . ' rows instead of names and one refund. ' . $shop->failure());
        $shop->assert($added[1][2] === $order->getIncrementId(), 'The row is ' . json_encode($added[1]));
        $shop->assert($added[1][3] > 0 && $added[1][5] === 'checkmo', 'The row is ' . json_encode($added[1]));
    }],

    'ai-flag-angry-reviews' => ['doubles' => $ai, 'try' => function (Shop $shop): void {
        $ai = $shop->om->get(Provider::class);
        $ai->requests = [];
        $ai->replies = ['Yes.', 'no'];
        $product = $shop->product();
        $shop->review($product, 2, 0, 'Third time it arrived broken!');
        $shop->deliver();
        $shop->review($product, 2, 0, 'A bit small.');
        $shop->deliver();
        $shop->assertNotice('Angry review for ' . $product->getName(), 'Jane, 2 of 5 stars: My opinion. Third time it arrived broken!');
        $shop->assert($shop->noticeCount() === 1, 'It flagged the harmless review, too.');
        $question = $ai->requests[0]['messages'][0]['text'];
        $shop->assert(str_contains($question, '<data>Third time it arrived broken!</data>'), 'The AI was asked: ' . $question);
    }],

    'ai-short-descriptions' => ['doubles' => $ai, 'try' => function (Shop $shop): void {
        $ai = $shop->om->get(Provider::class);
        $ai->requests = [];
        $ai->replies = ['A chair for long evenings.'];
        $new = $shop->product(['status' => 2, 'name' => 'Chair Oslo']);
        $enabled = $shop->product();
        $finished = $shop->product(['status' => 2, 'short_description' => 'My own words.']);
        $shop->deliver();
        $text = static fn ($product): string => (string) $shop->loadProduct((int) $product->getId())->getShortDescription();
        $shop->assert($text($new) === 'A chair for long evenings.', 'It says "' . $text($new) . '". ' . $shop->failure());
        $shop->assert($text($enabled) === '', 'It changed a product that customers already see.');
        $shop->assert($text($finished) === 'My own words.', 'It replaced a text.');
        $shop->assertNotice('Check the short description of Chair Oslo', 'A chair for long evenings.');
        $shop->assert(count($ai->requests) === 1, 'It asked the AI ' . count($ai->requests) . ' times.');
    }],
];
