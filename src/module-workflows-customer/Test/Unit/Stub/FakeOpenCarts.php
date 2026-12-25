<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

use MageOS\WorkflowsCustomer\Model\OpenCarts;

class FakeOpenCarts extends OpenCarts
{
    /** @var int[] customers whose carts are gone */
    public array $deleted = [];

    public function __construct()
    {
    }

    public function delete(int $customerId): void
    {
        $this->deleted[] = $customerId;
    }
}
