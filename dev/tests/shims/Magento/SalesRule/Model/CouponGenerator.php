<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\SalesRule\Model;

/**
 * Standalone-runner shim, see README.md.
 */
class CouponGenerator
{
    /**
     * @param array $parameters
     * @return string[]
     */
    public function generateCodes(array $parameters)
    {
        throw new \RuntimeException('generateCodes() not implemented in shim');
    }
}
