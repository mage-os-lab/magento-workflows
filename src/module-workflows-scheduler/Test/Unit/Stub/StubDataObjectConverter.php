<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Stub;

use Magento\Framework\Api\ExtensibleDataObjectConverter;

/**
 * For tests whose records are DataObjects, which need no conversion
 */
class StubDataObjectConverter extends ExtensibleDataObjectConverter
{
    public function __construct()
    {
    }

    public function toNestedArray($dataObject, $skipCustomAttributes = [], $dataObjectType = null)
    {
        throw new \RuntimeException('toNestedArray() not expected in these tests');
    }
}
