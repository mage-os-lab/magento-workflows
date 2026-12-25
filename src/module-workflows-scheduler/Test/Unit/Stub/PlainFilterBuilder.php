<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Stub;

use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;

/**
 * FilterBuilder without the object factory behind it
 */
class PlainFilterBuilder extends FilterBuilder
{
    /** @var array<string, mixed> */
    private array $values = [];

    public function __construct()
    {
    }

    public function create()
    {
        $filter = new Filter($this->values);
        $this->values = [];
        return $filter;
    }

    public function setField($field)
    {
        $this->values['field'] = $field;
        return $this;
    }

    public function setValue($value)
    {
        $this->values['value'] = $value;
        return $this;
    }

    public function setConditionType($type)
    {
        $this->values['condition_type'] = $type;
        return $this;
    }
}
