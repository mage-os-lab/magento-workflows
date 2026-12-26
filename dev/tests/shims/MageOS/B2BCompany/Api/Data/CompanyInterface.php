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
interface CompanyInterface
{
    public const NAME = 'name';

    public const EMAIL = 'email';

    public const PAYMENT_TERMS = 'payment_terms';

    public const CUSTOMER_GROUP_ID = 'customer_group_id';
}
