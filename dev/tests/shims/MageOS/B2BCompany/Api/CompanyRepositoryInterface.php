<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\B2BCompany\Api;

use MageOS\B2BCompany\Api\Data\CompanyInterface;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface CompanyRepositoryInterface
{
    public function save(CompanyInterface $company): CompanyInterface;

    public function get(int $entityId): CompanyInterface;

    public function delete(CompanyInterface $company): bool;
}
