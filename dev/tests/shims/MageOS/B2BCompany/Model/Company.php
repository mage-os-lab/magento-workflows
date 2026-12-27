<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\B2BCompany\Model;

use MageOS\B2BCompany\Api\Data\CompanyExtensionInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use Magento\Framework\Model\AbstractModel;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class Company extends AbstractModel implements CompanyInterface
{
    public function getEntityId(): ?int
    {
        return $this->getData('entity_id');
    }

    public function getName(): ?string
    {
        return $this->getData('name');
    }

    public function getStatus(): int
    {
        return (int) $this->getData('status');
    }

    public function setStatus(int $status): CompanyInterface
    {
        return $this->setData('status', $status);
    }

    public function getExtensionAttributes(): ?CompanyExtensionInterface
    {
        return null;
    }
}
