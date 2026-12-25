<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Framework\DataObject;

/**
 * The payment of FakeOrder, by card unless told otherwise
 */
class FakePayment extends DataObject
{
    public function canCapture(): bool
    {
        return $this->getData('can_capture') ?? true;
    }

    public function getMethodInstance(): self
    {
        return $this;
    }

    public function isGateway(): bool
    {
        return $this->getData('is_gateway') ?? true;
    }
}
