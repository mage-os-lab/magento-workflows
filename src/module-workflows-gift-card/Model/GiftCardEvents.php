<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model;

use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes what happens to gift cards, for workflows. The events name a card
 * by its ID, never by its code.
 */
class GiftCardEvents
{
    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly GiftCardData $giftCardData
    ) {
    }

    public function created(string $code): void
    {
        $this->eventPublisher->publishSafely('gift_card.created', function () use ($code): ?array {
            $cardId = $this->giftCardData->findId($code);
            $card = $cardId === null ? null : $this->giftCardData->getCard($cardId);

            return $card === null ? null : ['entity_id' => $cardId, 'store_id' => $card['store_id']];
        });
    }

    public function redeemed(string $code, int $orderId, string $orderNumber, int $storeId): void
    {
        $this->eventPublisher->publishSafely(
            'gift_card.redeemed',
            function () use ($code, $orderId, $orderNumber, $storeId): ?array {
                $cardId = $this->giftCardData->findId($code);

                return $cardId === null ? null : [
                    'gift_card_id' => $cardId,
                    'amount' => $this->giftCardData->getUsedAmount($cardId, $orderNumber),
                    'order_id' => $orderId,
                    'order_number' => $orderNumber,
                    'store_id' => $storeId,
                ];
            }
        );
    }
}
