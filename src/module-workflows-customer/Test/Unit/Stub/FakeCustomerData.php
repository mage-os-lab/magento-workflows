<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Stub;

use Magento\Customer\Api\Data\CustomerInterface;

/**
 * A customer made of plain data.
 */
class FakeCustomerData implements CustomerInterface
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(public array $values = [])
    {
    }

    public function getId()
    {
        return $this->values['id'] ?? null;
    }

    public function setId($value)
    {
        return $this->set('id', $value);
    }

    public function getGroupId()
    {
        return $this->values['group_id'] ?? null;
    }

    public function setGroupId($value)
    {
        return $this->set('group_id', $value);
    }

    public function getDefaultBilling()
    {
        return $this->values['default_billing'] ?? null;
    }

    public function setDefaultBilling($value)
    {
        return $this->set('default_billing', $value);
    }

    public function getDefaultShipping()
    {
        return $this->values['default_shipping'] ?? null;
    }

    public function setDefaultShipping($value)
    {
        return $this->set('default_shipping', $value);
    }

    public function getConfirmation()
    {
        return $this->values['confirmation'] ?? null;
    }

    public function setConfirmation($value)
    {
        return $this->set('confirmation', $value);
    }

    public function getCreatedAt()
    {
        return $this->values['created_at'] ?? null;
    }

    public function setCreatedAt($value)
    {
        return $this->set('created_at', $value);
    }

    public function getUpdatedAt()
    {
        return $this->values['updated_at'] ?? null;
    }

    public function setUpdatedAt($value)
    {
        return $this->set('updated_at', $value);
    }

    public function getCreatedIn()
    {
        return $this->values['created_in'] ?? null;
    }

    public function setCreatedIn($value)
    {
        return $this->set('created_in', $value);
    }

    public function getDob()
    {
        return $this->values['dob'] ?? null;
    }

    public function setDob($value)
    {
        return $this->set('dob', $value);
    }

    public function getEmail()
    {
        return $this->values['email'] ?? null;
    }

    public function setEmail($value)
    {
        return $this->set('email', $value);
    }

    public function getFirstname()
    {
        return $this->values['firstname'] ?? null;
    }

    public function setFirstname($value)
    {
        return $this->set('firstname', $value);
    }

    public function getLastname()
    {
        return $this->values['lastname'] ?? null;
    }

    public function setLastname($value)
    {
        return $this->set('lastname', $value);
    }

    public function getMiddlename()
    {
        return $this->values['middlename'] ?? null;
    }

    public function setMiddlename($value)
    {
        return $this->set('middlename', $value);
    }

    public function getPrefix()
    {
        return $this->values['prefix'] ?? null;
    }

    public function setPrefix($value)
    {
        return $this->set('prefix', $value);
    }

    public function getSuffix()
    {
        return $this->values['suffix'] ?? null;
    }

    public function setSuffix($value)
    {
        return $this->set('suffix', $value);
    }

    public function getGender()
    {
        return $this->values['gender'] ?? null;
    }

    public function setGender($value)
    {
        return $this->set('gender', $value);
    }

    public function getStoreId()
    {
        return $this->values['store_id'] ?? null;
    }

    public function setStoreId($value)
    {
        return $this->set('store_id', $value);
    }

    public function getTaxvat()
    {
        return $this->values['taxvat'] ?? null;
    }

    public function setTaxvat($value)
    {
        return $this->set('taxvat', $value);
    }

    public function getWebsiteId()
    {
        return $this->values['website_id'] ?? null;
    }

    public function setWebsiteId($value)
    {
        return $this->set('website_id', $value);
    }

    public function getAddresses()
    {
        return $this->values['addresses'] ?? null;
    }

    public function setAddresses(?array $value = null)
    {
        return $this->set('addresses', $value);
    }

    public function getDisableAutoGroupChange()
    {
        return $this->values['disable_auto_group_change'] ?? null;
    }

    public function setDisableAutoGroupChange($value)
    {
        return $this->set('disable_auto_group_change', $value);
    }

    public function getExtensionAttributes()
    {
        return null;
    }

    public function setExtensionAttributes(\Magento\Customer\Api\Data\CustomerExtensionInterface $value)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getCustomAttribute($attributeCode)
    {
        return null;
    }

    public function setCustomAttribute($attributeCode, $attributeValue)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function getCustomAttributes()
    {
        return [];
    }

    public function setCustomAttributes(array $attributes)
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    private function set(string $key, mixed $value): self
    {
        $this->values[$key] = $value;
        return $this;
    }
}
