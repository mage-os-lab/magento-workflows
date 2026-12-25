<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Newsletter\Model\Subscriber;
use MageOS\WorkflowsNewsletter\Model\SubscriberStatus;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes newsletter.subscription_changed when somebody subscribes, unsubscribes
 * or changes to another status. For a new subscriber from_status is empty.
 *
 * "Subscribe Customer" in a workflow publishes it, too. A workflow that would
 * start itself with it is stopped by the dispatcher.
 */
class SubscriptionChangeObserver implements ObserverInterface
{
    public const EVENT_NAME = 'newsletter.subscription_changed';

    public function __construct(
        private readonly EventPublisher $eventPublisher
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $subscriber = $observer->getEvent()->getData('subscriber')
            ?? $observer->getEvent()->getData('data_object')
            ?? $observer->getEvent()->getData('object');
        if (!$subscriber instanceof Subscriber || !$subscriber->getId()) {
            return;
        }

        $origStatus = $subscriber->getOrigData('subscriber_status');
        $toStatus = (int)$subscriber->getSubscriberStatus();
        // Unchanged status on an existing subscriber: not a subscription event.
        if ($origStatus !== null && (int)$origStatus === $toStatus) {
            return;
        }
        $fromStatus = $origStatus === null ? null : (int)$origStatus;

        $this->eventPublisher->publishSafely(self::EVENT_NAME, static fn (): array => [
            // 'subscriberId' hydrates the snapshot via SubscriberHydrationService::getById
            'subscriberId' => (int)$subscriber->getId(),
            'entity_id' => (int)$subscriber->getId(),
            'from_status' => $fromStatus,
            'from_status_label' => $fromStatus === null ? null : SubscriberStatus::label($fromStatus),
            'to_status' => $toStatus,
            'to_status_label' => SubscriberStatus::label($toStatus),
            'subscriber_email' => (string)$subscriber->getSubscriberEmail(),
            'store_id' => (int)$subscriber->getStoreId(),
            'customer_id' => (int)$subscriber->getCustomerId(),
        ]);
    }
}
