<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Sales\Api\Data;

/**
 * Standalone-runner shim, see README.md.
 */
class CreditmemoItemCreationInterfaceFactory
{
    /**
     * @param array $data
     * @return mixed
     */
    public function create(array $data = [])
    {
        throw new \RuntimeException('create() not implemented in shim');
    }
}
