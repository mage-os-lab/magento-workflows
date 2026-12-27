<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Api;

/**
 * Standalone-runner shim, see README.md.
 */
class SimpleDataObjectConverter
{
    public static function snakeCaseToUpperCamelCase($input)
    {
        return str_replace('_', '', ucwords($input, '_'));
    }
}
