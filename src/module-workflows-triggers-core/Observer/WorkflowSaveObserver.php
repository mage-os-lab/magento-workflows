<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\WorkflowsTriggersCore\Model\SubscriptionManager;

/**
 * Subscribes a workflow to its event when it is saved, and ends that when it is deleted. Only a
 * workflow that is on or in a trial run gets events.
 *
 * An error stops the save: a workflow must not look turned on and never start.
 */
class WorkflowSaveObserver implements ObserverInterface
{
    private const DELETE_EVENT_SUFFIX = '_delete_after';

    public function __construct(
        private readonly SubscriptionManager $subscriptionManager
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $workflow = $observer->getEvent()->getData('object')
            ?? $observer->getEvent()->getData('data_object');
        if (!$workflow instanceof WorkflowInterface) {
            return;
        }

        if ($this->isDeleteEvent($observer) || !$this->isActiveWorkflow($workflow)) {
            $this->subscriptionManager->disableSubscription($workflow);
            $this->subscriptionManager->disableStaleWaitSubscriptions((int) $workflow->getWorkflowId());

            return;
        }

        // ensureSubscription internally releases the trigger binding for
        // non-event trigger types; wait subscriptions are trigger-type
        // independent (a scheduled workflow with wait steps still listens).
        $this->subscriptionManager->ensureSubscription($workflow);
        $this->subscriptionManager->ensureWaitSubscriptions($workflow, $this->waitEventsOf($workflow));
    }

    /**
     * Wait events referenced by the saved definition. An unparseable
     * definition contributes none (and releases stale wait subscriptions) —
     * definition validity is the save pipeline's concern, not the
     * subscription sync's.
     *
     * @return string[]
     */
    private function waitEventsOf(WorkflowInterface $workflow): array
    {
        try {
            return Definition::fromJson((string) $workflow->getDefinition())->getWaitEvents();
        } catch (\InvalidArgumentException $e) {
            return [];
        }
    }

    private function isDeleteEvent(Observer $observer): bool
    {
        return str_ends_with((string) $observer->getEvent()->getName(), self::DELETE_EVENT_SUFFIX);
    }

    private function isActiveWorkflow(WorkflowInterface $workflow): bool
    {
        return in_array(
            $workflow->getStatus(),
            [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW],
            true
        );
    }
}
