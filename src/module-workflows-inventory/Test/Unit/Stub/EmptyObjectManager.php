<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Test\Unit\Stub;

use Magento\Framework\ObjectManagerInterface;

/**
 * For classes that ask for an optional module, which isn't there in these tests
 */
class EmptyObjectManager implements ObjectManagerInterface
{
    public function create($type, array $arguments = [])
    {
        throw new \BadMethodCallException('Not expected in these tests');
    }

    public function get($type)
    {
        throw new \BadMethodCallException('Not expected in these tests');
    }

    public function configure(array $configuration)
    {
        throw new \BadMethodCallException('Not expected in these tests');
    }
}
