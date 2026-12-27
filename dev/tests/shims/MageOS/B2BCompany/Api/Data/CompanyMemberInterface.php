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
interface CompanyMemberInterface
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_BUYER = 'buyer';
}
