<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model;

use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Newsletter\Model\CustomerSubscriberCache;
use Magento\Newsletter\Model\ResourceModel\Subscriber\CollectionFactory;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriptionManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

/**
 * A customer's newsletter subscriptions, one for each website.
 */
class Subscriptions
{
    /**
     * @param SubscriptionManagerInterface $subscriptionManager
     * @param CollectionFactory $collectionFactory
     * @param StoreManagerInterface $storeManager
     * @param CustomerSubscriberCache $subscriberCache
     */
    public function __construct(
        private readonly SubscriptionManagerInterface $subscriptionManager,
        private readonly CollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly CustomerSubscriberCache $subscriberCache
    ) {
    }

    /**
     * All subscriptions of the account, and those made with its email before it existed
     *
     * @param CustomerInterface $customer
     * @return Subscriber[]
     */
    public function all(CustomerInterface $customer): array
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter(
            ['customer_id', 'subscriber_email'],
            [(int)$customer->getId(), (string)$customer->getEmail()]
        );
        /** @var Subscriber[] $subscribers */
        $subscribers = $collection->getItems();
        return array_values(array_filter(
            $subscribers,
            static fn (Subscriber $subscriber): bool => in_array(
                (int)$subscriber->getCustomerId(),
                [0, (int)$customer->getId()],
                true
            )
        ));
    }

    /**
     * The subscription on the website of a store
     *
     * @param CustomerInterface $customer
     * @param int $storeId
     * @return Subscriber|null
     */
    public function find(CustomerInterface $customer, int $storeId): ?Subscriber
    {
        foreach ($this->all($customer) as $subscriber) {
            if ($this->websiteId((int)$subscriber->getStoreId()) === $this->websiteId($storeId)) {
                return $subscriber;
            }
        }
        return null;
    }

    /**
     * The subscription of somebody without an account on the website of a store
     *
     * @param string $email
     * @param int $storeId
     * @return Subscriber|null
     */
    public function findByEmail(string $email, int $storeId): ?Subscriber
    {
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('subscriber_email', $email);
        /** @var Subscriber $subscriber */
        foreach ($collection->getItems() as $subscriber) {
            if ($this->websiteId((int)$subscriber->getStoreId()) === $this->websiteId($storeId)) {
                return $subscriber;
            }
        }
        return null;
    }

    /**
     * Subscribe the customer. Depending on the shop they have to confirm it first.
     *
     * @param CustomerInterface $customer
     * @param int $storeId
     * @return Subscriber
     */
    public function subscribe(CustomerInterface $customer, int $storeId): Subscriber
    {
        return $this->subscriptionManager->subscribeCustomer((int)$customer->getId(), $storeId);
    }

    /**
     * End a subscription
     *
     * Magento answers "unsubscribe" for somebody who hasn't confirmed yet with
     * another request to confirm, so those are ended quietly.
     *
     * @param CustomerInterface $customer
     * @param Subscriber $subscriber
     * @return void
     */
    public function unsubscribe(CustomerInterface $customer, Subscriber $subscriber): void
    {
        $status = (int)$subscriber->getSubscriberStatus();
        if ($status === Subscriber::STATUS_SUBSCRIBED) {
            $this->subscriptionManager->unsubscribeCustomer(
                (int)$customer->getId(),
                (int)$subscriber->getStoreId()
            );
        } elseif ($status !== Subscriber::STATUS_UNSUBSCRIBED) {
            $this->end($customer, $subscriber);
        }
    }

    /**
     * End all subscriptions quietly and replace the email address in them
     *
     * @param CustomerInterface $customer
     * @param string $placeholder
     * @return void
     */
    public function forget(CustomerInterface $customer, string $placeholder): void
    {
        foreach ($this->all($customer) as $subscriber) {
            $subscriber->setSubscriberEmail($placeholder);
            $this->end($customer, $subscriber);
        }
    }

    /**
     * The given store, or for workflows without one the customer's own
     *
     * @param CustomerInterface $customer
     * @param int $storeId
     * @return int
     */
    public function storeId(CustomerInterface $customer, int $storeId): int
    {
        if ($storeId || (int)$customer->getStoreId()) {
            return $storeId ?: (int)$customer->getStoreId();
        }
        /** @var Website $website */
        $website = $this->storeManager->getWebsite((int)$customer->getWebsiteId());
        return (int)$website->getDefaultStore()->getId();
    }

    /**
     * Save a subscription as ended without an email to the customer
     *
     * @param CustomerInterface $customer
     * @param Subscriber $subscriber
     * @return void
     */
    private function end(CustomerInterface $customer, Subscriber $subscriber): void
    {
        $subscriber->setSubscriberStatus(Subscriber::STATUS_UNSUBSCRIBED)->save();
        // Otherwise Magento restores the old subscription when it saves the customer
        $this->subscriberCache->setCustomerSubscriber((int)$customer->getId(), null);
    }

    /**
     * Website of a store
     *
     * @param int $storeId
     * @return int
     */
    private function websiteId(int $storeId): int
    {
        return (int)$this->storeManager->getStore($storeId)->getWebsiteId();
    }
}
