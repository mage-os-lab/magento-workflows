<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Api\Search;

/**
 * Standalone-runner shim for Magento\Framework\Api\Search\FilterGroup.
 */
class FilterGroup
{
    public function __construct(private readonly array $data = [])
    {
    }

    public function getFilters()
    {
        return $this->data['filter_groups'] ?? $this->data['filters'] ?? null;
    }
}
