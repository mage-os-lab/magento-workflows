<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsSales\Model\OrderLock;

class FakeOrderLock extends OrderLock
{
    public int $uses = 0;

    public function __construct()
    {
    }

    public function with(Order $order, callable $work): ActionResultInterface
    {
        $this->uses++;
        return $work();
    }
}
