<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Test\Unit\Stub;

use MageOS\WorkflowsGiftCard\Model\GiftCardData;

/**
 * One gift card with the ID 5
 */
class FakeGiftCardData extends GiftCardData
{
    public const CODE = 'E8213F19AD447F3A';

    public function __construct()
    {
    }

    public function getCard(int $cardId): ?array
    {
        return ['entity_id' => $cardId, 'code_end' => '7F3A', 'balance' => '20.0000', 'store_id' => 3];
    }

    public function getCurrency(int $storeId): string
    {
        return 'EUR';
    }

    public function findId(string $code): ?int
    {
        return $code === self::CODE ? 5 : null;
    }

    public function getUsedAmount(int $cardId, string $orderNumber): float
    {
        return 12.5;
    }
}
