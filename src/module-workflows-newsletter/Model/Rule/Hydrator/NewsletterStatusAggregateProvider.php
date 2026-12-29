<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model\Rule\Hydrator;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Newsletter\Model\Subscriber;
use MageOS\Workflows\Model\Rule\GuestAggregateProviderInterface;
use MageOS\WorkflowsNewsletter\Model\SubscriberStatus;
use MageOS\WorkflowsNewsletter\Model\Subscriptions;
use MageOS\WorkflowsNewsletter\Model\UnsubscribeLink;

/**
 * Conditions on the newsletter subscription of a customer, on the website of their account or of the order of a guest:
 *
 *   - newsletter_status, missing for somebody who never subscribed
 *   - is_newsletter_subscribed, "No" for them
 *
 * and for emails the link with which they leave the newsletter.
 */
class NewsletterStatusAggregateProvider implements GuestAggregateProviderInterface
{
    private const ATTRIBUTE_METADATA = [
        'newsletter_status' => ['label' => 'Newsletter Status', 'input_type' => 'select'],
        'is_newsletter_subscribed' => ['label' => 'Is Newsletter Subscribed', 'input_type' => 'boolean'],
    ];

    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly Subscriptions $subscriptions,
        private readonly UnsubscribeLink $unsubscribeLink
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        $metadata = self::ATTRIBUTE_METADATA;
        $metadata['newsletter_status']['options'] = SubscriberStatus::options(...);
        return $metadata;
    }

    /**
     * @return array{newsletter_status?: int, is_newsletter_subscribed?: bool, unsubscribe_url?: string|null}
     */
    public function getAggregates(int $customerId): array
    {
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (NoSuchEntityException) {
            return [];
        }
        return $this->describe($this->subscriptions->find($customer, $this->subscriptions->storeId($customer, 0)));
    }

    /**
     * @return array{
     *     newsletter_status?: int,
     *     is_newsletter_subscribed: bool,
     *     unsubscribe_url?: string|null,
     *     unsubscribe_one_click_url?: string|null
     * }
     */
    public function getGuestAggregates(string $email, int $storeId): array
    {
        $subscriber = $this->subscriptions->findByEmail($email, $storeId);
        $aggregates = $this->describe($subscriber);
        if ($subscriber !== null) {
            $aggregates[UnsubscribeLink::ONE_CLICK_FIELD] = $this->unsubscribeLink->getOneClick($subscriber);
        }
        return $aggregates;
    }

    /**
     * @return array{newsletter_status?: int, is_newsletter_subscribed: bool, unsubscribe_url?: string|null}
     */
    private function describe(?Subscriber $subscriber): array
    {
        if ($subscriber === null) {
            return ['is_newsletter_subscribed' => false];
        }
        $status = (int)$subscriber->getSubscriberStatus();

        return [
            'newsletter_status' => $status,
            'is_newsletter_subscribed' => $status === Subscriber::STATUS_SUBSCRIBED,
            UnsubscribeLink::FIELD => $this->unsubscribeLink->get($subscriber),
        ];
    }
}
