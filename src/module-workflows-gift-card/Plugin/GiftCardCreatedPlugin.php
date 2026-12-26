<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Plugin;

use MageOS\GiftCard\Model\GiftCards;
use MageOS\WorkflowsGiftCard\Model\GiftCardEvents;

/**
 * Notices new gift cards. The module has no events of its own.
 */
class GiftCardCreatedPlugin
{
    public function __construct(
        private readonly GiftCardEvents $giftCardEvents
    ) {
    }

    public function afterCreate(GiftCards $subject, string $code): string
    {
        $this->giftCardEvents->created($code);

        return $code;
    }
}
