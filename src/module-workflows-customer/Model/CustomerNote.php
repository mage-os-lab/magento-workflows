<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model;

use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;

/**
 * The team's note about a customer, editable on the customer page in the admin.
 *
 * It's a system attribute on purpose: APIs hand all other attributes to the
 * customer, who could read and change them.
 */
class CustomerNote
{
    public const ATTRIBUTE = 'staff_note';

    /**
     * @param CustomerFactory $customerFactory
     * @param CustomerResource $customerResource
     */
    public function __construct(
        private readonly CustomerFactory $customerFactory,
        private readonly CustomerResource $customerResource
    ) {
    }

    /**
     * The current note, '' when there is none
     *
     * @param int $customerId
     * @return string
     */
    public function get(int $customerId): string
    {
        $attribute = $this->customerResource->getAttribute(self::ATTRIBUTE);
        if (!$attribute) {
            return '';
        }
        $connection = $this->customerResource->getConnection();
        $select = $connection->select()
            ->from($attribute->getBackendTable(), 'value')
            ->where('attribute_id = ?', (int)$attribute->getAttributeId())
            ->where('entity_id = ?', $customerId);

        return (string)$connection->fetchOne($select);
    }

    /**
     * Replace the note; '' removes it
     *
     * @param int $customerId
     * @param string $note
     * @return void
     */
    public function save(int $customerId, string $note): void
    {
        $customer = $this->customerFactory->create();
        $customer->setId($customerId);
        $customer->setData(self::ATTRIBUTE, $note === '' ? null : $note);
        $this->customerResource->saveAttribute($customer, self::ATTRIBUTE);
    }
}
