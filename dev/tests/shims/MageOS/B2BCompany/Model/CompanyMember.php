<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\B2BCompany\Model;

use MageOS\B2BCompany\Api\Data\CompanyMemberInterface;
use Magento\Framework\Model\AbstractModel;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class CompanyMember extends AbstractModel implements CompanyMemberInterface
{
    public function getMemberId(): ?int
    {
        return $this->getData('member_id');
    }
}
