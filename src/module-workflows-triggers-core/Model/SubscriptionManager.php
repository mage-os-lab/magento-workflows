<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Model;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Math\Random;
use MageOS\AsyncEvents\Api\AsyncEventRepositoryInterface;
use MageOS\AsyncEvents\Api\Data\AsyncEventInterface;
use MageOS\AsyncEvents\Api\Data\AsyncEventInterfaceFactory;
use MageOS\Workflows\Api\Data\WorkflowInterface;

/**
 * The Async Events subscriptions behind workflows: one for the event that starts
 * a workflow, and one for each event a step waits for. The recipient says whose
 * it is, "workflow:<id>" or "workflow:<id>:wait:<event>".
 *
 * Async Events never changes the event of a subscription, it ignores a new one
 * without an error. So a workflow with another trigger gets another
 * subscription, and the old one is switched off.
 *
 * Subscriptions are switched off but never deleted, they own the log of their
 * events. SubscriptionOwnershipPlugin refuses changes from anywhere else.
 */
class SubscriptionManager
{
    private const FIELD_RECIPIENT_URL = 'recipient_url';

    /**
     * @param array<string, bool> $directEvents event sources that deliver to a specific workflow themselves
     */
    public function __construct(
        private readonly AsyncEventRepositoryInterface $asyncEventRepository,
        private readonly AsyncEventInterfaceFactory $asyncEventFactory,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly OwnershipBypassRegistry $bypassRegistry,
        private readonly Random $random,
        private readonly array $directEvents = []
    ) {
    }

    /**
     * Listen to the event that starts the workflow. Workflows without one, such
     * as planned ones, stop listening.
     */
    public function ensureSubscription(WorkflowInterface $workflow): void
    {
        $workflowId = (int) $workflow->getWorkflowId();
        if ($workflowId <= 0) {
            return;
        }
        if ($workflow->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || isset($this->directEvents[$workflow->getTriggerRef()])
        ) {
            $this->disableSubscription($workflow);

            return;
        }

        $this->listenTo($this->recipientFor($workflowId), $workflow->getTriggerRef());
    }

    public function disableSubscription(WorkflowInterface $workflow): void
    {
        $workflowId = (int) $workflow->getWorkflowId();
        if ($workflowId <= 0) {
            return;
        }

        $this->disable($this->find($this->recipientFor($workflowId)));
    }

    /**
     * Listen to exactly these events for the steps that wait
     *
     * @param string[] $events
     */
    public function ensureWaitSubscriptions(WorkflowInterface $workflow, array $events): void
    {
        $workflowId = (int) $workflow->getWorkflowId();
        if ($workflowId <= 0) {
            return;
        }

        $events = array_values(array_diff($events, array_keys($this->directEvents)));
        foreach ($events as $event) {
            $this->listenTo($this->waitRecipientPrefix($workflowId) . $event, $event);
        }

        $this->disableStaleWaitSubscriptions($workflowId, $events);
    }

    /**
     * @param string[] $keepEvents
     */
    public function disableStaleWaitSubscriptions(int $workflowId, array $keepEvents = []): void
    {
        if ($workflowId <= 0) {
            return;
        }

        $this->disable(array_filter(
            $this->find($this->waitRecipientPrefix($workflowId) . '%', 'like'),
            static fn (AsyncEventInterface $subscription): bool
                => !in_array((string) $subscription->getEventName(), $keepEvents, true)
        ));
    }

    /**
     * One reusable, hidden subscriber per event, independent of all live
     * starts and waits. Keep the row for Async Events' delivery log.
     */
    public function record(string $event, bool $listen): void
    {
        $recipient = WorkflowNotifier::RECORDING_PREFIX . $event;
        if ($listen) {
            $this->listenTo($recipient, $event);
        } else {
            $this->disable($this->find($recipient));
        }
    }

    private function recipientFor(int $workflowId): string
    {
        return WorkflowNotifier::RECIPIENT_PREFIX . $workflowId;
    }

    private function waitRecipientPrefix(int $workflowId): string
    {
        return $this->recipientFor($workflowId) . WorkflowNotifier::WAIT_INFIX;
    }

    private function listenTo(string $recipient, string $event): void
    {
        $current = null;
        $others = [];
        foreach ($this->find($recipient) as $subscription) {
            if ($current === null && (string) $subscription->getEventName() === $event) {
                $current = $subscription;
            } else {
                $others[] = $subscription;
            }
        }

        if ($current === null) {
            $current = $this->asyncEventFactory->create();
            $current->setRecipientUrl($recipient);
            $current->setEventName($event);
            $current->setVerificationToken($this->random->getRandomString(32));
        }
        if (!$current->getStatus() || (string) $current->getMetadata() !== WorkflowNotifier::NOTIFIER_NAME) {
            $current->setMetadata(WorkflowNotifier::NOTIFIER_NAME);
            $current->setStatus(true);
            $this->save($current);
        }

        $this->disable($others);
    }

    /**
     * @param AsyncEventInterface[] $subscriptions
     */
    private function disable(array $subscriptions): void
    {
        foreach ($subscriptions as $subscription) {
            if ($subscription->getStatus()) {
                $subscription->setStatus(false);
                $this->save($subscription);
            }
        }
    }

    /**
     * @return AsyncEventInterface[]
     */
    private function find(string $recipient, string $condition = 'eq'): array
    {
        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter(self::FIELD_RECIPIENT_URL, $recipient, $condition)
            ->create();

        /** @var AsyncEventInterface[] $subscriptions */
        $subscriptions = $this->asyncEventRepository->getList($searchCriteria)->getItems();

        return array_values($subscriptions);
    }

    private function save(AsyncEventInterface $subscription): void
    {
        // Nobody signed in chose these events, so there are no permissions to check
        $this->bypassRegistry->bypass(fn () => $this->asyncEventRepository->save($subscription, false));
    }
}
