<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\User\Model;

/**
 * Standalone-runner shim, see README.md.
 */
class UserFactory
{
    public function create(array $data = [])
    {
        return new User();
    }
}
