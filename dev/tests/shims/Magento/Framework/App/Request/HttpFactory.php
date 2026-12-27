<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\App\Request;

/**
 * Standalone-runner shim, see README.md.
 */
class HttpFactory
{
    public function create(array $data = [])
    {
        return new Http();
    }
}
