<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Loyalty\Model;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class Points
{
    public const EARN = 'earn';
    public const RETURN = 'return';
    public const REFUND = 'refund';
    public const ADJUST = 'adjust';

    public function getBalance(int $customerId): int
    {
        return 0;
    }

    public function add(int $customerId, int $points, string $type, array $entry = []): bool
    {
        return false;
    }

    public function spend(int $customerId, int $points, string $type, array $entry = []): bool
    {
        return false;
    }
}
