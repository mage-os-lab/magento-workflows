<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Plugin;

use Magento\Framework\Model\AbstractModel;
use MageOS\B2BCompany\Model\ResourceModel\CompanyMember;
use MageOS\WorkflowsB2b\Model\CompanyEvents;

/**
 * Notices new members of a company and changes of their role
 */
class MemberSavedPlugin
{
    public function __construct(
        private readonly CompanyEvents $companyEvents
    ) {
    }

    public function aroundSave(CompanyMember $subject, callable $proceed, AbstractModel $member): mixed
    {
        $isNew = !$member->getId();
        $oldRole = $member->getStoredData()['role_code'] ?? $member->getOrigData('role_code');
        $result = $proceed($member);

        if ($isNew) {
            $this->companyEvents->memberAdded((int) $member->getId());
        } elseif ($oldRole !== null && $oldRole !== $member->getData('role_code')) {
            $this->companyEvents->memberRoleChanged((int) $member->getId(), (string) $oldRole);
        }
        return $result;
    }
}
