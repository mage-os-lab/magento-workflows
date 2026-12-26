<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\B2BCompany\Api;

use MageOS\B2BCompany\Api\Data\CompanyMemberInterface;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface CompanyMemberRepositoryInterface
{
    public function get(int $memberId): CompanyMemberInterface;
}
