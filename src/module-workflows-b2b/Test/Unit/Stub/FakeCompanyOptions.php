<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Stub;

use MageOS\WorkflowsB2b\Model\CompanyOptions;

class FakeCompanyOptions extends CompanyOptions
{
    public function __construct()
    {
    }

    public function getRoles(): array
    {
        return [['value' => 'admin', 'label' => 'Admin'], ['value' => 'buyer', 'label' => 'Buyer']];
    }

    public function getCustomerGroups(): array
    {
        return [['value' => '1', 'label' => 'General'], ['value' => '2', 'label' => 'Wholesale']];
    }

    public function getWebsites(): array
    {
        return [['value' => '1', 'label' => 'Main Website']];
    }
}
