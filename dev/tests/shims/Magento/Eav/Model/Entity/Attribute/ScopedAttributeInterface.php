<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Eav\Model\Entity\Attribute;

/**
 * Standalone-runner shim with the real values.
 */
interface ScopedAttributeInterface
{
    public const SCOPE_STORE = 0;
    public const SCOPE_GLOBAL = 1;
    public const SCOPE_WEBSITE = 2;
}
