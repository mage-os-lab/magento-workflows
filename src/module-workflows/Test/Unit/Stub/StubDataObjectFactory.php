<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;

/**
 * Magento generates this factory. The unit tests of a real shop get an empty
 * one or one that needs an object manager.
 */
class StubDataObjectFactory extends DataObjectFactory
{
    public function __construct()
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data = []): DataObject
    {
        return new DataObject((array) ($data['data'] ?? []));
    }
}
