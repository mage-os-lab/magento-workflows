<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

use Magento\Customer\Model\CustomerRegistry;
use Magento\Framework\DataObject;

class FakeCustomerRegistry extends CustomerRegistry
{
    public DataObject $secureData;

    public function __construct()
    {
        $this->secureData = new DataObject();
    }

    public function retrieve($customerId)
    {
        return new DataObject(['store_id' => 3]);
    }

    public function retrieveSecureData($customerId)
    {
        return $this->secureData;
    }
}
