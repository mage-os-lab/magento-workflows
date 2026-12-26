<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Plugin;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use MageOS\WorkflowsCustomer\Model\ExecutionPiiScrubber;
use Psr\Log\LoggerInterface;

/**
 * Removes a deleted customer from stored runs, see ExecutionPiiScrubber.
 *
 * deleteById() of the repository doesn't call delete(), so both are covered. It loads the customer
 * first, because the email address is gone afterwards. The customer is deleted already when
 * removing the data fails, so that is only logged, as an error somebody has to look at.
 */
class CustomerErasureScrubPlugin
{
    public function __construct(
        private readonly ExecutionPiiScrubber $scrubber,
        private readonly LoggerInterface $logger
    ) {
    }

    public function afterDelete(
        CustomerRepositoryInterface $subject,
        bool $result,
        CustomerInterface $customer
    ): bool {
        if ($result) {
            $this->scrubSafely((int) $customer->getId(), (string) $customer->getEmail());
        }
        return $result;
    }

    /**
     * @param int|string $customerId
     */
    public function aroundDeleteById(
        CustomerRepositoryInterface $subject,
        callable $proceed,
        $customerId
    ): bool {
        $email = '';
        try {
            $email = (string) $subject->getById((int) $customerId)->getEmail();
        } catch (\Throwable) {
            // Missing customer: let proceed() raise the canonical exception.
        }

        $result = (bool) $proceed($customerId);
        if ($result) {
            $this->scrubSafely((int) $customerId, $email);
        }
        return $result;
    }

    private function scrubSafely(int $customerId, string $email): void
    {
        try {
            $this->scrubber->scrubForCustomer($customerId, $email);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                'GDPR erasure scrub of workflow executions FAILED for deleted customer %d; '
                . 'their PII may persist in mageos_workflow_execution until retention pruning: %s',
                $customerId,
                $e->getMessage()
            ));
        }
    }
}
