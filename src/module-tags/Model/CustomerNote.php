<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Customer\Model\CustomerFactory;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Tags\Api\CustomerNoteInterface;

/**
 * It's a system attribute on purpose: APIs hand all other attributes to the
 * customer, who could read and change them.
 */
class CustomerNote implements CustomerNoteInterface
{
    public const ATTRIBUTE = 'staff_note';

    /** Bytes that fit into the database; MySQL cuts the rest off without a word */
    private const MAX_BYTES = 65535;

    public function __construct(
        private readonly CustomerFactory $customerFactory,
        private readonly CustomerResource $customerResource
    ) {
    }

    /**
     * @inheritDoc
     */
    public function get(int $customerId): string
    {
        $this->checkCustomer($customerId);
        $attribute = $this->customerResource->getAttribute(self::ATTRIBUTE);
        if (!$attribute) {
            return '';
        }
        $connection = $this->customerResource->getConnection();
        $select = $connection->select()
            ->from($attribute->getBackendTable(), 'value')
            ->where('attribute_id = ?', (int) $attribute->getAttributeId())
            ->where('entity_id = ?', $customerId);

        return (string) $connection->fetchOne($select);
    }

    /**
     * @inheritDoc
     */
    public function save(int $customerId, string $note): string
    {
        $note = trim($note);
        if (strlen($note) > self::MAX_BYTES) {
            throw new LocalizedException(__('The note is too long. Shorten it.'));
        }
        $this->checkCustomer($customerId);
        $customer = $this->customerFactory->create();
        $customer->setId($customerId);
        $customer->setData(self::ATTRIBUTE, $note === '' ? null : $note);
        $this->customerResource->saveAttribute($customer, self::ATTRIBUTE);

        return $note;
    }

    /**
     * @throws NoSuchEntityException
     */
    private function checkCustomer(int $customerId): void
    {
        if (!$this->customerResource->checkCustomerId($customerId)) {
            throw new NoSuchEntityException(RecordType::Customer->describeMissing($customerId));
        }
    }
}
