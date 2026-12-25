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
 * Publishes customer.confirmed when an account that waited for the confirmation
 * of its email address becomes active.
 */
class CustomerConfirmedObserver implements ObserverInterface
{
    public const EVENT_NAME = 'customer.confirmed';

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $customer = $observer->getEvent()->getData('customer');
        if (!$customer instanceof Customer
            || (string) $customer->getOrigData('confirmation') === ''
            || (string) $customer->getData('confirmation') !== ''
        ) {
            return;
        }
        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            'entity_id' => (int) $customer->getId(),
            'store_id' => (int) $customer->getStoreId(),
        ]);
    }
}
