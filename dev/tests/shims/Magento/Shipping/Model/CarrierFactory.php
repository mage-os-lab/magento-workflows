<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Shipping\Model;

/**
 * Standalone-runner shim, see README.md.
 */
class CarrierFactory
{
    public function create($carrierCode, $storeId = null)
    {
        throw new \RuntimeException('create() not implemented in shim');
    }
}
