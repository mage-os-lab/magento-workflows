<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Sales\Model\Order\Invoice;

/**
 * An invoice that counts how often it was registered (which is when payment providers are asked).
 */
class FakeInvoice extends Invoice
{
    public array $values = [];
    public float $qty = 2.0;
    public int $registerCalls = 0;
    public ?\Throwable $throwOnRegister = null;
    public int $state = Invoice::STATE_PAID;

    public function __construct(private readonly FakeOrder $fakeOrder)
    {
    }

    public function setData($key, $value = null)
    {
        $this->values[$key] = $value;
        return $this;
    }

    public function register()
    {
        $this->registerCalls++;
        if ($this->throwOnRegister !== null) {
            throw $this->throwOnRegister;
        }
        return $this;
    }

    public function getOrder()
    {
        return $this->fakeOrder;
    }

    public function getTotalQty()
    {
        return $this->qty;
    }

    public function getEntityId()
    {
        return 900;
    }

    public function getIncrementId()
    {
        return 'INV-900';
    }

    public function getGrandTotal()
    {
        return 49.5;
    }

    public function getState()
    {
        return $this->state;
    }
}
