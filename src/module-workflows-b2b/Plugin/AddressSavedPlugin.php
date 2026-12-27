<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Plugin;

use Magento\Framework\Model\AbstractModel;
use MageOS\B2BCompany\Model\ResourceModel\CompanyAddress;
use MageOS\WorkflowsB2b\Model\CompanyEvents;

/**
 * Notices new addresses of a company
 */
class AddressSavedPlugin
{
    public function __construct(
        private readonly CompanyEvents $companyEvents
    ) {
    }

    public function aroundSave(CompanyAddress $subject, callable $proceed, AbstractModel $address): mixed
    {
        $isNew = !$address->getId();
        $result = $proceed($address);
        if ($isNew) {
            $this->companyEvents->addressAdded((int) $address->getId());
        }
        return $result;
    }
}
