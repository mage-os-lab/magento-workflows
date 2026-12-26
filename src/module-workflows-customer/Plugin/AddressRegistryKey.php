<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Plugin;

use Magento\Customer\Model\Address;
use MageOS\CommonAsyncEvents\Model\ProcessedCustomerAddressesRegistry;

/**
 * Common Async Events 0.6.3 indexes addresses by address_id. Customer EAV models have entity_id.
 * Supply the missing key only to the registry so distinct addresses stay distinct in the same request.
 */
class AddressRegistryKey
{
    /**
     * @return array{Address}|null
     */
    public function beforeIsCustomerProcessed(
        ProcessedCustomerAddressesRegistry $subject,
        Address $customerAddress
    ): ?array {
        return $this->withKey($customerAddress);
    }

    /**
     * @return array{Address}|null
     */
    public function beforeSetCustomerAddressProcessed(
        ProcessedCustomerAddressesRegistry $subject,
        Address $customerAddress
    ): ?array {
        return $this->withKey($customerAddress);
    }

    /**
     * @return array{Address}|null
     */
    private function withKey(Address $address): ?array
    {
        if ($address->getData('address_id') !== null || !$address->getId()) {
            return null;
        }
        $copy = clone $address;
        $copy->setData('address_id', $address->getId());
        return [$copy];
    }
}
