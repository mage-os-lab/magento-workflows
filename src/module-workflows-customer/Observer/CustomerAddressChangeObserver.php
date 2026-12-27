<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Observer;

use Magento\Customer\Model\Address;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes customer.address_changed when an address of a customer is created,
 * changed or deleted.
 *
 * The record of the event is the customer. The address comes with it: of a
 * deleted one that's all there is, the customer doesn't have it any more.
 */
class CustomerAddressChangeObserver implements ObserverInterface
{
    public const EVENT_NAME = 'customer.address_changed';

    private const CHANGE_CREATED = 'created';
    private const CHANGE_UPDATED = 'updated';
    private const CHANGE_DELETED = 'deleted';

    private const DELETE_EVENT = 'customer_address_delete_after';

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        // AbstractModel::_getEventData() always carries the model under
        // 'data_object' regardless of _eventObject, so it is the robust key;
        // 'address'/'object' are read as belt-and-braces fallbacks.
        $address = $event->getData('data_object')
            ?? $event->getData('address')
            ?? $event->getData('object');
        if (!$address instanceof Address || !$address->getId()) {
            return;
        }

        $customerId = (int) $address->getCustomerId();
        if ($customerId === 0) {
            // No owning customer to hydrate/condition against (should not happen
            // for a customer_address row, but fail safe rather than publish an
            // unhydratable event).
            return;
        }

        $changeType = $this->resolveChangeType((string) $event->getName(), $address);
        if ($changeType === self::CHANGE_UPDATED && !$this->hasChanged($address)) {
            // Saving a customer saves all their addresses again
            return;
        }

        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            // 'customerId' hydrates via CustomerRepositoryInterface::getById($customerId)
            'customerId' => $customerId,
            // entity_id = the OWNER customer id (the condition entity)
            'entity_id' => $customerId,
            'change_type' => $changeType,
            'address_id' => (int) $address->getId(),
            'country_id' => $address->getCountryId(),
            'region' => $address->getRegion(),
            'postcode' => $address->getPostcode(),
            'city' => $address->getCity(),
            'is_default_billing' => (bool) $address->getIsDefaultBilling(),
            'is_default_shipping' => (bool) $address->getIsDefaultShipping(),
            'store_id' => (int) $address->getCustomer()->getStoreId(),
        ]);
    }

    private function hasChanged(Address $address): bool
    {
        foreach ((array) $address->getOrigData() as $key => $value) {
            // Loose on purpose: the database returns "1" for 1
            if ($key !== 'updated_at' && $address->getData($key) != $value) {
                return true;
            }
        }
        return false;
    }

    private function resolveChangeType(string $eventName, Address $address): string
    {
        if ($eventName === self::DELETE_EVENT) {
            return self::CHANGE_DELETED;
        }
        // save_after: a brand-new address has no pre-save entity_id snapshot.
        $origId = $address->getOrigData('entity_id');
        return ($origId === null || $origId === '' || (int) $origId === 0)
            ? self::CHANGE_CREATED
            : self::CHANGE_UPDATED;
    }
}
