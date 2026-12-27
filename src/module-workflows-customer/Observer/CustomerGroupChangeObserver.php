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
 * Publishes customer.group_changed when a customer moves to another group. A new customer
 * is customer.created.
 */
class CustomerGroupChangeObserver implements ObserverInterface
{
    public const EVENT_NAME = 'customer.group_changed';

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $customer = $observer->getEvent()->getData('customer')
            ?? $observer->getEvent()->getData('object');
        if (!$customer instanceof Customer || !$customer->getId()) {
            return;
        }

        $fromGroupId = $customer->getOrigData('group_id');
        $toGroupId = $customer->getGroupId();
        if ($fromGroupId === null || (int) $fromGroupId === (int) $toGroupId) {
            return;
        }

        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            // 'customerId' hydrates via CustomerRepositoryInterface::getById($customerId)
            'customerId' => (int) $customer->getId(),
            'entity_id' => (int) $customer->getId(),
            'from_group_id' => (int) $fromGroupId,
            'to_group_id' => (int) $toGroupId,
            'store_id' => (int) $customer->getStoreId(),
        ]);
    }
}
