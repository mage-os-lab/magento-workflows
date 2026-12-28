<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Plugin;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCustomer\Action\Customer\Anonymize;
use MageOS\WorkflowsNewsletter\Model\Subscriptions;

/**
 * Ends the newsletter subscriptions of a customer who gets anonymized.
 *
 * Runs before the action, while the email address still leads to them. If it
 * fails, the customer isn't changed and the whole step is retried.
 */
class AnonymizeUnsubscribePlugin
{
    /**
     * @param CustomerRepositoryInterface $customerRepository
     * @param Subscriptions $subscriptions
     */
    public function __construct(
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly Subscriptions $subscriptions
    ) {
    }

    /**
     * End the subscriptions, then anonymize
     *
     * @param Anonymize $subject
     * @param callable $proceed
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return ActionResultInterface
     */
    public function aroundExecute(
        Anonymize $subject,
        callable $proceed,
        ExecutionContextInterface $ctx,
        array $config
    ): ActionResultInterface {
        // The action refuses to run in a moment, so nothing may happen here
        if (!$subject->isConfirmed($config)) {
            return $proceed($ctx, $config);
        }

        try {
            $this->subscriptions->forget(
                $this->customerRepository->getById($ctx->getEntityId()),
                sprintf(Anonymize::EMAIL_PATTERN, $ctx->getEntityId())
            );
        } catch (NoSuchEntityException $e) {
            return $proceed($ctx, $config);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t end the newsletter subscription: %1', $e->getMessage()),
                true
            );
        }

        $result = $proceed($ctx, $config);

        return $result->getStatus() === ActionResultInterface::STATUS_SUCCESS
            ? ActionResult::success($result->getOutput() + ['unsubscribed' => true])
            : $result;
    }
}
