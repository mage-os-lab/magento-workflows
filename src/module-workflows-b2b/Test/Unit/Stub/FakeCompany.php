<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Stub;

use MageOS\B2BCompany\Api\Data\CompanyExtensionInterface;
use MageOS\B2BCompany\Model\Company;

class FakeCompany extends Company
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values = [])
    {
        $this->_data = $values + ['entity_id' => 7, 'name' => 'Miller Ltd.', 'email' => 'office@example.com', 'status' => 1];
        $this->_origData = $this->_data;
    }

    public function getExtensionAttributes(): ?CompanyExtensionInterface
    {
        return $this->_data['extension'] ?? null;
    }
}
