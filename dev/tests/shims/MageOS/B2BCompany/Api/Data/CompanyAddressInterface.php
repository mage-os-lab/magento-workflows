<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\B2BCompany\Api\Data;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface CompanyAddressInterface
{
    public const TYPE_LEGAL = 'legal';

    public const TYPE_BILLING = 'billing';

    public const TYPE_SHIPPING = 'shipping';
}
