<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Plugin;

use Magento\Customer\Model\AuthenticationInterface;
use Magento\Customer\Model\CustomerRegistry;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes customer.locked when too many wrong passwords lock an account.
 */
class CustomerLockedPlugin
{
    public const EVENT_NAME = 'customer.locked';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly CustomerRegistry $customerRegistry
    ) {
    }

    /**
     * @param int $customerId
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     */
    public function aroundProcessAuthenticationFailure(
        AuthenticationInterface $subject,
        callable $proceed,
        $customerId
    ): void {
        $before = $this->getLockedUntil($customerId);
        $proceed($customerId);
        $after = $this->getLockedUntil($customerId);

        // Another failure while locked only extends the lock
        if ($after === '' || $before !== '') {
            return;
        }
        $this->eventPublisher->publishSafely(self::EVENT_NAME, fn (): array => [
            'entity_id' => (int) $customerId,
            'failed_logins' => (int) $this->customerRegistry->retrieveSecureData($customerId)->getData('failures_num'),
            'locked_until' => $after,
            'store_id' => (int) $this->customerRegistry->retrieve($customerId)->getStoreId(),
        ]);
    }

    /**
     * @param int $customerId
     * @return string UTC date, empty when the account isn't locked
     */
    private function getLockedUntil($customerId): string
    {
        $lockedUntil = (string) $this->customerRegistry->retrieveSecureData($customerId)->getData('lock_expires');
        return $lockedUntil > gmdate('Y-m-d H:i:s') ? $lockedUntil : '';
    }
}
