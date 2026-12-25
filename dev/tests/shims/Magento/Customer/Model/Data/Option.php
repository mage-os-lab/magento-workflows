<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Customer\Model\Data;

/**
 * Standalone-runner shim, see README.md. A plain data object, as in Magento.
 */
class Option
{
    public function __construct(private readonly array $data = [])
    {
    }

    public function getLabel()
    {
        return $this->data['label'] ?? null;
    }

    public function getValue()
    {
        return $this->data['value'] ?? null;
    }
}
