<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\WorkflowsCatalog\Observer\ProductSaveObserver;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\FakeProduct;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\RecordingEventPublisher;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\SaleFixture;
use PHPUnit\Framework\TestCase;

class ProductSaveObserverTest extends TestCase
{
    private object $sales;

    public function setUp(): void
    {
        $this->sales = SaleFixture::saleStarts();
    }

    private function observerEvent(mixed $product): Observer
    {
        return new Observer(['event' => new Event($product === null ? [] : ['product' => $product])]);
    }

    private function existing(array $data, array $orig, bool $hasChanges = true, int $storeId = 0): FakeProduct
    {
        return new FakeProduct(
            id: 42,
            sku: 'HAT-1',
            data: $data,
            origData: ['entity_id' => 42] + $orig,
            isNew: false,
            hasChanges: $hasChanges,
            storeId: $storeId
        );
    }

    public function testNewProductPublishesNothing(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        $product = new FakeProduct(
            id: 7,
            sku: 'NEW-1',
            data: ['type_id' => 'configurable', 'price' => 20.0, 'status' => 1],
            origData: [],
            isNew: true,
            storeId: 3
        );
        $observer->execute($this->observerEvent($product));

        $this->assertSame([], $publisher->eventNames());
    }

    public function testExistingProductWithNonTransitionChangesIsSilent(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        $observer->execute($this->observerEvent(
            $this->existing(['price' => 10.0, 'status' => 1], ['price' => 10.0, 'status' => 1])
        ));

        $this->assertSame([], $publisher->eventNames());
    }

    public function testNoOpSaveIsSilent(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        // hasDataChanges() false and no price/status transition.
        $observer->execute($this->observerEvent(
            $this->existing(['price' => 10.0, 'status' => 1], ['price' => 10.0, 'status' => 1], hasChanges: false)
        ));

        $this->assertCount(0, $publisher->published);
    }

    public function testPriceChangeFiresPriceChanged(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        $observer->execute($this->observerEvent(
            $this->existing(['price' => 8.5, 'status' => 1], ['price' => 10.0, 'status' => 1], storeId: 2)
        ));

        $this->assertSame(
            ['catalog.product.price_changed'],
            $publisher->eventNames()
        );
        $priceEvent = $publisher->only('catalog.product.price_changed')[0]['data'];
        $this->assertSame(10.0, $priceEvent['from_price']);
        $this->assertSame(8.5, $priceEvent['to_price']);
        $this->assertSame(2, $priceEvent['store_id'], 'scoped price change reports the save store scope');
        $this->assertSame('HAT-1', $priceEvent['sku']);
    }

    public function testASpecialPriceIsAPriceChangeAndStartsASale(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);
        $plain = ['price' => 60.0, 'status' => 1];
        $sale = $plain + ['special_price' => '45', 'special_from_date' => '2026-12-24 00:00:00'];

        $observer->execute($this->observerEvent($this->existing($sale, $plain)));
        $data = $publisher->only('catalog.product.price_changed')[0]['data'];
        $this->assertSame([60.0, 45.0, 60.0], [$data['from_price'], $data['to_price'], $data['to_regular_price']]);
        $this->assertSame([42], $this->sales->started);

        // The sale ends, and it is not a new one
        $observer->execute($this->observerEvent($this->existing(['special_price' => ''] + $sale, $sale)));
        $data = $publisher->only('catalog.product.price_changed')[1]['data'];
        $this->assertSame([45.0, 60.0], [$data['from_price'], $data['to_price']]);

        // Somebody who loaded only the name doesn't change the price
        $observer->execute($this->observerEvent($this->existing(['name' => 'New'], $sale)));
        $observer->execute($this->observerEvent(
            $this->existing(['special_from_date' => '2026-12-31 00:00:00'] + $sale, $plain)
        ));
        $this->assertCount(2, $publisher->only('catalog.product.price_changed'));
        $this->assertSame([42], $this->sales->started);
    }

    public function testEqualPriceDoesNotFirePriceChanged(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        $observer->execute($this->observerEvent(
            $this->existing(['price' => 10.0, 'status' => 1], ['price' => 10.0, 'status' => 1])
        ));

        $this->assertCount(0, $publisher->only('catalog.product.price_changed'));
    }

    public function testStatusChangeFiresStatusChangedWithLabels(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        // status 1 (enabled) -> 2 (disabled)
        $observer->execute($this->observerEvent(
            $this->existing(['price' => 10.0, 'status' => 2], ['price' => 10.0, 'status' => 1])
        ));

        $statusEvent = $publisher->only('catalog.product.status_changed')[0]['data'];
        $this->assertSame('enabled', $statusEvent['from_status']);
        $this->assertSame('disabled', $statusEvent['to_status']);
    }

    public function testPriceAndStatusChangeFireBothTransitions(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        $observer->execute($this->observerEvent(
            $this->existing(['price' => 5.0, 'status' => 2], ['price' => 9.0, 'status' => 1])
        ));

        $this->assertSame(
            [
                'catalog.product.price_changed',
                'catalog.product.status_changed',
            ],
            $publisher->eventNames()
        );
    }

    public function testNewProductNeverFiresPriceOrStatusTransitions(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        $product = new FakeProduct(
            id: 7,
            sku: 'NEW-1',
            data: ['price' => 20.0, 'status' => 1],
            origData: [],
            isNew: true
        );
        $observer->execute($this->observerEvent($product));

        $this->assertCount(0, $publisher->only('catalog.product.price_changed'));
        $this->assertCount(0, $publisher->only('catalog.product.status_changed'));
    }

    public function testNoProductInEventIsIgnored(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new ProductSaveObserver($publisher, SaleFixture::customerPrice(), $this->sales);

        $observer->execute($this->observerEvent(null));

        $this->assertCount(0, $publisher->published);
    }
}
