<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\B2BCompany\Model\Invite;

use MageOS\B2BCompany\Api\Data\CompanyMemberInterface;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class InviteNotifier
{
    public function send(CompanyMemberInterface $member, string $token): void
    {
    }
}
