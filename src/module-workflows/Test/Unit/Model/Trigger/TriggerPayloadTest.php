<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Trigger;

use Magento\Framework\DataObject;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class TriggerPayloadTest extends TestCase
{
    public function testLoadsTheRecordAgainAndKeepsWhatOnlyTheEventKnew(): void
    {
        $payload = $this->payload(['qty' => 95, 'price' => 40, 'store_id' => 0, 'rp_token' => 'secret']);
        $event = ['entity_id' => 7, 'store_id' => 2, 'qty' => 3, 'price' => 45, 'by' => 'Ben'];
        $fields = $payload->getEventFields('catalog_product', 7, $event);
        $this->assertSame(['entity_id', 'by'], $fields);

        $this->assertEquals(
            // "New quantity" is declared by the event, the special price is gone in the meantime
            ['entity_id' => 7, 'store_id' => 2, 'qty' => 3, 'price' => 40, 'by' => 'Ben'],
            $payload->refresh('catalog_product', 7, $event + ['special_price' => 30], 'stock.changed', $fields)
        );
        $this->assertEquals(
            30,
            $payload->refresh('catalog_product', 7, $event + ['special_price' => 30])['special_price'],
            'Older runs did not note the fields of their event'
        );
    }

    public function testKeepsTheDataOfADeletedRecord(): void
    {
        $event = ['entity_id' => 7, TriggerPayload::KEY_DELETED => true, 'price' => 45];

        $this->assertSame($event, $this->payload(['price' => 40])->refresh('catalog_product', 7, $event));
        $this->assertSame($event, $this->payload([])->refreshItem('catalog_product', $event));
    }

    public function testKnowsTheNewAddressOfTheCustomerBehindAReview(): void
    {
        $event = ['entity_id' => 7, 'customer_id' => 4, 'customer_email' => 'old@example.com', 'rating' => 5];

        $now = $this->payload(['price' => 40])->refresh('catalog_product', 7, $event, 'review.created', []);
        $this->assertSame('new@example.com', $now['customer_email']);
        $this->assertSame(5, $now['rating']);
    }

    public function testRefreshesTheShortRecordsOfADigest(): void
    {
        $payload = $this->payload(['price' => 40, 'name' => 'Bag']);

        $this->assertEquals(
            ['entity_id' => 7, 'price' => 40, 'special_price' => null, 'qty' => 3],
            $payload->refreshItem(
                'catalog_product',
                ['entity_id' => 7, 'price' => 45, 'special_price' => 30, 'qty' => 3],
                'stock.changed'
            )
        );
        $this->assertNull($payload->refreshItem('catalog_product', ['entity_id' => 8, 'price' => 45]));
    }

    /**
     * @param array<string, mixed> $product
     */
    private function payload(array $product): TriggerPayload
    {
        return new TriggerPayload(
            new StubTriggerRegistry([
                'stock.changed' => ['fields' => [['name' => 'qty', 'label' => 'New quantity']]],
                'review.created' => ['fields' => [
                    ['name' => 'rating', 'label' => 'Stars'],
                    ['name' => 'customer_email', 'label' => 'Email'],
                ]],
            ]),
            new StubHydrationProvider([
                'catalog_product:7' => new DataObject($product),
                'customer:4' => new DataObject(['email' => 'new@example.com']),
            ]),
            new StubRecordAccess()
        );
    }
}
