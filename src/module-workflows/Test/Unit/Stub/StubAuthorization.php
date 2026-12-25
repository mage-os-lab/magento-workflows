<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\AuthorizationInterface;

/**
 * Allows everything but the named permissions
 */
class StubAuthorization implements AuthorizationInterface
{
    /**
     * @param string[] $denied
     */
    public function __construct(private readonly array $denied = [])
    {
    }

    /**
     * @inheritDoc
     */
    public function isAllowed($resource, $privilege = null)
    {
        return !in_array($resource, $this->denied, true);
    }
}
