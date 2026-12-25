<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Action\DailyLimit;

/**
 * Counts in memory
 */
class FakeDailyLimit extends DailyLimit
{
    /** @var array<string, float> */
    public array $used = [];

    public function __construct()
    {
    }

    public function take(string $code, float $amount, float $limit): bool
    {
        $used = ($this->used[$code] ?? 0) + $amount;
        if ($used > $limit) {
            return false;
        }
        $this->used[$code] = $used;
        return true;
    }
}
