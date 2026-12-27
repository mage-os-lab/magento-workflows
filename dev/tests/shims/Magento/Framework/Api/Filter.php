<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Api;

/**
 * Standalone-runner shim for Magento\Framework\Api\Filter.
 */
class Filter
{
    public function __construct(private readonly array $data = [])
    {
    }

    public function getField()
    {
        return $this->data['field'] ?? null;
    }

    public function getValue()
    {
        return $this->data['value'] ?? null;
    }

    public function getConditionType()
    {
        return $this->data['condition_type'] ?? 'eq';
    }
}
