<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\WorkflowsSales\Observer\OrderStatusChangeObserver;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class OrderStatusChangeObserverTest extends TestCase
{
    private function observerEvent(?FakeOrder $order): Observer
    {
        $data = $order === null ? [] : ['order' => $order];
        return new Observer(['event' => new Event($data)]);
    }

    public function testPublishesFromAndToStatusOnRealChange(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new OrderStatusChangeObserver($publisher);

        $observer->execute($this->observerEvent(new FakeOrder(11, 'processing', 'pending', '100000011')));

        $this->assertCount(1, $publisher->published);
        $this->assertSame('sales.order.status_changed', $publisher->published[0]['event']);
        $this->assertSame(11, $publisher->published[0]['data']['id']);
        $this->assertSame(11, $publisher->published[0]['data']['entity_id']);
        $this->assertSame('pending', $publisher->published[0]['data']['from_status']);
        $this->assertSame('processing', $publisher->published[0]['data']['to_status']);
    }

    public function testOrderSavedTwiceStartsFromTheLastStatus(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new OrderStatusChangeObserver($publisher);
        $order = new class (11, '', 'pending') extends FakeOrder {
            public string $newStatus = 'processing';

            public function getStatus(): string
            {
                return $this->newStatus;
            }
        };

        $observer->execute($this->observerEvent($order));
        $order->newStatus = 'complete';
        $observer->execute($this->observerEvent($order));
        $observer->execute($this->observerEvent($order));

        $this->assertSame(
            [['pending', 'processing'], ['processing', 'complete']],
            array_map(
                static fn (array $event): array => [$event['data']['from_status'], $event['data']['to_status']],
                $publisher->published
            )
        );
    }

    public function testDoesNotFireWhenStatusUnchanged(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new OrderStatusChangeObserver($publisher);

        $observer->execute($this->observerEvent(new FakeOrder(11, 'processing', 'processing')));

        $this->assertCount(0, $publisher->published);
    }

    public function testDoesNotFireForNewOrderWithNullOriginalStatus(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new OrderStatusChangeObserver($publisher);

        $observer->execute($this->observerEvent(new FakeOrder(11, 'pending', null)));

        $this->assertCount(0, $publisher->published, 'order creation is covered by sales.order.created');
    }

    public function testDoesNotFireWithoutPersistedEntityId(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new OrderStatusChangeObserver($publisher);

        $observer->execute($this->observerEvent(new FakeOrder(0, 'processing', 'pending')));

        $this->assertCount(0, $publisher->published);
    }

    public function testDoesNotFireWithoutOrderInEvent(): void
    {
        $publisher = new RecordingEventPublisher();
        $observer = new OrderStatusChangeObserver($publisher);

        $observer->execute($this->observerEvent(null));

        $this->assertCount(0, $publisher->published);
    }
}
