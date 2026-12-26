<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\GiftCard\Model;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class GiftCards
{
    public function create(
        float $balance,
        array $card = [],
        ?string $orderNumber = null,
        ?string $adminUser = null
    ): string {
        return '';
    }
}
