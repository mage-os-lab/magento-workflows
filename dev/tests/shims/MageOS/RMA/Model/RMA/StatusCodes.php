<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\RMA\Model\RMA;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class StatusCodes
{
    public const NEW_REQUEST = 'new_request';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const RECEIVED_BY_ADMIN = 'received_by_admin';
    public const CANCELED_BY_CUSTOMER = 'canceled_by_customer';
    public const RESOLVED = 'resolved';
}
