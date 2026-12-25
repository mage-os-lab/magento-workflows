<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

use MageOS\WorkflowsCustomer\Model\CustomerNote;

/**
 * Keeps the notes in memory.
 */
class FakeCustomerNote extends CustomerNote
{
    /** @var array<int, string> */
    public array $notes = [];
    public int $saves = 0;

    public function __construct()
    {
    }

    public function get(int $customerId): string
    {
        return $this->notes[$customerId] ?? '';
    }

    public function save(int $customerId, string $note): void
    {
        $this->saves++;
        $this->notes[$customerId] = $note;
    }
}
