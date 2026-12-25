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
interface AuthenticationInterface
{
    public function processAuthenticationFailure($customerId);

    public function unlock($customerId);

    public function isLocked($customerId);

    public function authenticate($customerId, $password);
}
