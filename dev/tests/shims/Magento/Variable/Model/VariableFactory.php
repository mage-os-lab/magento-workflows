<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Variable\Model;

/**
 * Standalone-runner shim, generated in a real shop.
 */
class VariableFactory
{
    public function create(array $data = [])
    {
        return new Variable();
    }
}
