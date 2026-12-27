<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model\Rule\Hydrator;

use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;

/**
 * The data of a newsletter subscriber, for the event newsletter.subscription_changed and for
 * conditions. Magento has no repository that etc/async_events.xml could name instead.
 */
class SubscriberHydrationService
{
    public function __construct(
        private readonly SubscriberFactory $subscriberFactory
    ) {
    }

    /**
     * Empty when the subscriber doesn't exist any more
     *
     * @return array<string, mixed>
     */
    public function getById(int $subscriberId): array
    {
        $subscriber = $this->load($subscriberId);

        return $subscriber === null ? [] : self::toFlatArray($subscriber);
    }

    public function load(int $subscriberId): ?Subscriber
    {
        $subscriber = $this->subscriberFactory->create();
        $subscriber->load($subscriberId);

        return $subscriber->getId() ? $subscriber : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function toFlatArray(Subscriber $subscriber): array
    {
        $subscriberId = (int)$subscriber->getId();
        $customerId = (int)$subscriber->getCustomerId();
        return [
            'entity_id' => $subscriberId,
            'subscriber_id' => $subscriberId,
            'subscriber_email' => (string)$subscriber->getSubscriberEmail(),
            'subscriber_status' => (int)$subscriber->getSubscriberStatus(),
            'store_id' => (int)$subscriber->getStoreId(),
            'customer_id' => $customerId,
            'is_customer' => $customerId > 0,
            'change_status_at' => $subscriber->getChangeStatusAt(),
        ];
    }
}
