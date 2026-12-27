<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Observer;

use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes customer.deleted without personal data. It would be stored with
 * the run, after the customer asked to be forgotten.
 */
class CustomerDeletedObserver implements ObserverInterface
{
    public const EVENT_NAME = 'customer.deleted';

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $customer = $observer->getEvent()->getData('data_object');
        if (!$customer instanceof Customer || !$customer->getId()) {
            return;
        }
        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            'entity_id' => (int) $customer->getId(),
            'customer_id' => (int) $customer->getId(),
            'group_id' => (int) $customer->getData('group_id'),
            'website_id' => (int) $customer->getData('website_id'),
            'registered_at' => (string) $customer->getData('created_at'),
            'store_id' => (int) $customer->getStoreId(),
        ]);
    }
}
