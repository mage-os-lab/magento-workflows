<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Catalog\Model\Product;

/**
 * Standalone-runner shim, see README.md.
 */
class Type
{
    public const TYPE_BUNDLE = 'bundle';

    public function toOptionArray()
    {
        throw new \RuntimeException('toOptionArray() not implemented in shim');
    }
}
