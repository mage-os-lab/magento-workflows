<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Customer\Model\ResourceModel\Customer;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class CollectionFactory
{
    public function create(array $data = [])
    {
        throw new \RuntimeException('Override create() in a test double.');
    }
}
