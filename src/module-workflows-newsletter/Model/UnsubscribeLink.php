<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model;

use Magento\Newsletter\Model\ResourceModel\Subscriber\CollectionFactory;
use Magento\Newsletter\Model\Subscriber;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Magento's own link with which somebody leaves the newsletter
 */
class UnsubscribeLink
{
    /** What it is called in the data of a customer or subscriber */
    public const FIELD = 'unsubscribe_url';

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param Subscriber $subscriber
     * @return string|null null for somebody who doesn't get the newsletter
     */
    public function get(Subscriber $subscriber): ?string
    {
        return (int) $subscriber->getSubscriberStatus() === Subscriber::STATUS_SUBSCRIBED
            // Some imports forget the code, and without it the link does nothing
            && (string) $subscriber->getCode() !== ''
                ? $subscriber->getUnsubscriptionLink()
                : null;
    }

    /**
     * For many customers at once, on the website of their account
     *
     * @param array<int, array<string, mixed>> $customers with email and website_id, by ID
     * @return array<int, string> by customer, only those who get the newsletter
     */
    public function getOfCustomers(array $customers): array
    {
        if ($customers === []) {
            return [];
        }
        $collection = $this->collectionFactory->create();
        $collection->addFieldToFilter('subscriber_status', Subscriber::STATUS_SUBSCRIBED);
        $collection->addFieldToFilter(
            ['customer_id', 'subscriber_email'],
            [['in' => array_keys($customers)], ['in' => array_column($customers, 'email')]]
        );
        $byPerson = [];
        /** @var Subscriber $subscriber */
        foreach ($collection as $subscriber) {
            // Before there was an account, a subscription only knew the email address
            $person = (int) $subscriber->getCustomerId() ?: strtolower((string) $subscriber->getSubscriberEmail());
            $store = $this->storeManager->getStores(true)[(int) $subscriber->getStoreId()] ?? null;
            $byPerson[$person][(int) $store?->getWebsiteId()] = $subscriber;
        }
        $links = [];
        foreach ($customers as $id => $customer) {
            $subscriber = $byPerson[$id][(int) ($customer['website_id'] ?? 0)]
                ?? $byPerson[strtolower((string) ($customer['email'] ?? ''))][(int) ($customer['website_id'] ?? 0)]
                ?? null;
            $links[$id] = $subscriber === null ? null : $this->get($subscriber);
        }
        return array_filter($links);
    }
}
