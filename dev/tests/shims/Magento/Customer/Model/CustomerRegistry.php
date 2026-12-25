<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Customer\Model;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class CustomerRegistry
{
    public function retrieve($customerId)
    {
        throw new \RuntimeException('Override retrieve() in a test double.');
    }

    public function retrieveSecureData($customerId)
    {
        throw new \RuntimeException('Override retrieveSecureData() in a test double.');
    }
}
