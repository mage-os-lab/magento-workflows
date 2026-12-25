<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Stub;

use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;

/**
 * FilterGroupBuilder without the object factory behind it
 */
class PlainFilterGroupBuilder extends FilterGroupBuilder
{
    /** @var array<int, \Magento\Framework\Api\Filter> */
    private array $filters = [];

    public function __construct()
    {
    }

    public function create()
    {
        return new FilterGroup(['filters' => $this->filters]);
    }

    public function setFilters($filters)
    {
        $this->filters = $filters;
        return $this;
    }
}
