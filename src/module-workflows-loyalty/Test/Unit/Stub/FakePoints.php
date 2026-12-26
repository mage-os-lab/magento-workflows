<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsLoyalty\Test\Unit\Stub;

use MageOS\Loyalty\Model\Points;

/**
 * A balance in memory
 */
class FakePoints extends Points
{
    /** @var array<int, mixed[]> customer, points, type, entry */
    public array $entries = [];
    public ?\Exception $problem = null;

    public function __construct(public int $balance = 0)
    {
    }

    public function getBalance(int $customerId): int
    {
        return $this->balance;
    }

    public function add(int $customerId, int $points, string $type, array $entry = []): bool
    {
        if ($this->problem !== null) {
            throw $this->problem;
        }
        $this->balance += $points;
        $this->entries[] = [$customerId, $points, $type, $entry];
        return true;
    }

    public function spend(int $customerId, int $points, string $type, array $entry = []): bool
    {
        return $points <= $this->balance && $this->add($customerId, -$points, $type, $entry);
    }
}
