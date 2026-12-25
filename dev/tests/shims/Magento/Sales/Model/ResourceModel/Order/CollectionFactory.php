<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Sales\Model\ResourceModel\Order;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class CollectionFactory
{
    public function create($customerId = null)
    {
        throw new \RuntimeException('Override create() in a test double.');
    }
}
