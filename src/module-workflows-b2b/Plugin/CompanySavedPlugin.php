<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Plugin;

use Magento\Framework\Model\AbstractModel;
use MageOS\B2BCompany\Model\ResourceModel\Company;
use MageOS\WorkflowsB2b\Model\CompanyEvents;

/**
 * Notices new companies and changes of their status. The models have no events
 * of their own.
 */
class CompanySavedPlugin
{
    public function __construct(
        private readonly CompanyEvents $companyEvents
    ) {
    }

    public function aroundSave(Company $subject, callable $proceed, AbstractModel $company): mixed
    {
        $isNew = !$company->getId();
        // The original data still is what was loaded, or nothing, when the same object is saved again
        $oldStatus = $company->getStoredData()['status'] ?? $company->getOrigData('status');
        $result = $proceed($company);

        $newStatus = (int) $company->getData('status');
        if ($isNew) {
            $this->companyEvents->companyCreated((int) $company->getId());
        } elseif ($oldStatus !== null && (int) $oldStatus !== $newStatus) {
            $this->companyEvents->statusChanged((int) $company->getId(), (int) $oldStatus, $newStatus);
        }
        return $result;
    }
}
