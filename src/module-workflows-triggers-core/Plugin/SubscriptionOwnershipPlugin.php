<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Plugin;

use Magento\Framework\Exception\LocalizedException;
use MageOS\AsyncEvents\Api\AsyncEventRepositoryInterface;
use MageOS\AsyncEvents\Api\Data\AsyncEventInterface;
use MageOS\WorkflowsTriggersCore\Model\OwnershipBypassRegistry;
use MageOS\WorkflowsTriggersCore\Model\WorkflowNotifier;

/**
 * Only SubscriptionManager may change the subscriptions of workflows ("workflow:12"). With this
 * nobody can point the events of a workflow somewhere else in the admin or by REST, or point
 * another subscription at a workflow. See docs/10-security.md#subscription-ownership.
 *
 * The other arguments of the repository differ between versions of Async Events, so they are
 * passed on as they come.
 */
class SubscriptionOwnershipPlugin
{
    public function __construct(
        private readonly OwnershipBypassRegistry $bypassRegistry
    ) {
    }

    /**
     * @param mixed ...$args trailing repository arguments (e.g. $checkResources)
     * @return mixed
     * @throws LocalizedException
     */
    public function aroundSave(
        AsyncEventRepositoryInterface $subject,
        callable $proceed,
        AsyncEventInterface $asyncEvent,
        ...$args
    ) {
        if (!$this->bypassRegistry->isBypassed()) {
            $this->assertNotOwned((string) $asyncEvent->getRecipientUrl());
            $this->assertPersistedNotOwned($subject, (int) $asyncEvent->getSubscriptionId());
        }

        return $proceed($asyncEvent, ...$args);
    }

    /**
     * @param AsyncEventInterface|int $asyncEvent subscription entity or id,
     *        depending on the installed async-events repository signature
     * @param mixed ...$args
     * @return mixed
     * @throws LocalizedException
     */
    public function aroundDelete(
        AsyncEventRepositoryInterface $subject,
        callable $proceed,
        $asyncEvent,
        ...$args
    ) {
        if (!$this->bypassRegistry->isBypassed()) {
            if ($asyncEvent instanceof AsyncEventInterface) {
                $this->assertNotOwned((string) $asyncEvent->getRecipientUrl());
            } elseif (is_numeric($asyncEvent)) {
                $this->assertPersistedNotOwned($subject, (int) $asyncEvent);
            }
        }

        return $proceed($asyncEvent, ...$args);
    }

    /**
     * @throws LocalizedException
     */
    private function assertPersistedNotOwned(AsyncEventRepositoryInterface $repository, ?int $subscriptionId): void
    {
        if (!$subscriptionId) {
            return;
        }
        try {
            $persisted = $repository->get($subscriptionId);
        } catch (\Exception $exception) {
            return; // nothing persisted -> nothing to protect
        }
        $this->assertNotOwned((string) $persisted->getRecipientUrl());
    }

    /**
     * @throws LocalizedException
     */
    private function assertNotOwned(string $recipientUrl): void
    {
        if (!str_starts_with($recipientUrl, WorkflowNotifier::RECIPIENT_PREFIX)) {
            return;
        }

        $workflowId = substr($recipientUrl, strlen(WorkflowNotifier::RECIPIENT_PREFIX));
        throw new LocalizedException(
            __(
                'This subscription is managed by workflow #%1. '
                . 'Edit the workflow itself to change its trigger binding.',
                $workflowId !== '' ? $workflowId : '?'
            )
        );
    }
}
