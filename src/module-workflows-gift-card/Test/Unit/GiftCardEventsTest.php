<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Test\Unit;

use Magento\Framework\Event\Observer;
use Magento\Framework\Model\AbstractModel;
use MageOS\GiftCard\Model\GiftCards;
use MageOS\WorkflowsGiftCard\Model\GiftCardEvents;
use MageOS\WorkflowsGiftCard\Observer\GiftCardRedeemed;
use MageOS\WorkflowsGiftCard\Plugin\GiftCardCreatedPlugin;
use MageOS\WorkflowsGiftCard\Test\Unit\Stub\FakeGiftCardData;
use MageOS\WorkflowsTriggersCore\Service\FirstSave;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class GiftCardEventsTest extends TestCase
{
    private RecordingEventPublisher $publisher;
    private GiftCardEvents $events;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
        $this->events = new GiftCardEvents($this->publisher, new FakeGiftCardData());
    }

    public function testANewCardIsAnnouncedWithoutItsCode(): void
    {
        $giftCards = (new \ReflectionClass(GiftCards::class))->newInstanceWithoutConstructor();
        $result = (new GiftCardCreatedPlugin($this->events))->afterCreate($giftCards, FakeGiftCardData::CODE);

        $this->assertSame(FakeGiftCardData::CODE, $result);
        $this->assertSame(
            [['event' => 'gift_card.created', 'data' => ['entity_id' => 5, 'store_id' => 3]]],
            $this->publisher->published
        );
    }

    private function order(?string $codes, ?array $origData = null): AbstractModel
    {
        return new class ($codes, $origData) extends AbstractModel {
            public function __construct(?string $codes, ?array $origData)
            {
                $this->_data = [
                    'entity_id' => 42, 'increment_id' => '100000042', 'store_id' => 2, 'giftcard_code' => $codes,
                ];
                $this->_origData = $origData;
            }
        };
    }

    public function testACardThatPaysANewOrderIsAnnouncedOnce(): void
    {
        $observer = new GiftCardRedeemed($this->events, new FirstSave());
        $new = $this->order(FakeGiftCardData::CODE);
        $existing = $this->order(FakeGiftCardData::CODE, ['entity_id' => 42]);
        foreach ([$new, $new, $existing, $this->order(null)] as $order) {
            $observer->execute(new Observer(['order' => $order]));
        }

        $this->assertSame([['event' => 'gift_card.redeemed', 'data' => [
            'gift_card_id' => 5,
            'amount' => 12.5,
            'order_id' => 42,
            'order_number' => '100000042',
            'store_id' => 2,
        ]]], $this->publisher->published);
    }
}
