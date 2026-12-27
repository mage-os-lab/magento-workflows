<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Plugin;

use Magento\Customer\Model\Customer;
use Magento\Framework\Event\Observer;
use MageOS\CommonAsyncEvents\Model\ChangedCustomerDataRegistry;
use MageOS\CommonAsyncEvents\Model\ProcessedCustomersRegistry;
use MageOS\CommonAsyncEvents\Observer\CustomerSaveAfterObserver;
use MageOS\CommonAsyncEvents\Service\PublishingService;

/**
 * Common Async Events 0.6.3 recognises a registration by equal timestamps.
 * A save can cross a second, and two saves can fit inside one.
 */
class CustomerSaveEvent
{
    /** @var \WeakMap<Customer, bool> Whether the account had no ID before the save */
    private \WeakMap $registrations;

    public function __construct(
        private readonly ProcessedCustomersRegistry $processed,
        private readonly ChangedCustomerDataRegistry $changes,
        private readonly PublishingService $publisher
    ) {
        $this->registrations = new \WeakMap();
    }

    /**
     * customer_save_before sees the same model as the commit callback. A rollback
     * must not keep the customer in memory for the lifetime of a consumer.
     */
    public function beforeAddCustomerIfChanged(ChangedCustomerDataRegistry $subject, Customer $customer): void
    {
        $this->registrations[$customer] ??= !$customer->getId();
    }

    /**
     * Only intervene when the timestamps would send the wrong event. Keep the
     * provider's change detection, duplicate protection and after-commit publisher.
     */
    public function aroundExecute(CustomerSaveAfterObserver $subject, callable $proceed, Observer $observer): void
    {
        $customer = $observer->getEvent()->getData('customer');
        if (!$customer instanceof Customer || !isset($this->registrations[$customer])) {
            $proceed($observer);
            return;
        }
        $new = $this->registrations[$customer];
        unset($this->registrations[$customer]);
        if ($new === ($customer->getCreatedAt() === $customer->getUpdatedAt())) {
            $proceed($observer);
            return;
        }

        if ($this->processed->isCustomerProcessed($customer)
            || (!$new && !$this->changes->isCustomerDataChanged($customer))
        ) {
            return;
        }
        $this->publisher->publish($new ? 'customer.created' : 'customer.updated', [
            'customerId' => $customer->getId(),
        ]);
        $this->processed->setCustomerProcessed($customer);
    }
}
