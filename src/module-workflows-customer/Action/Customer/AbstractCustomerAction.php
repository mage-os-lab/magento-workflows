<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;

/**
 * What all customer actions share.
 */
abstract class AbstractCustomerAction extends AbstractAction
{
    /**
     * @param CustomerRepositoryInterface $customerRepository
     */
    public function __construct(
        protected readonly CustomerRepositoryInterface $customerRepository
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getGroup(): string
    {
        return (string)__('Customer');
    }

    /**
     * @inheritDoc
     */
    public function getApplicableEntities(): array
    {
        return ['customer'];
    }

    /**
     * The customer the workflow runs on, or the one of the current item
     *
     * @param ExecutionContextInterface $ctx
     * @return CustomerInterface
     * @throws MissingRecordException
     */
    protected function loadCustomer(ExecutionContextInterface $ctx)
    {
        try {
            return $this->customerRepository->getById($ctx->getEntityId());
        } catch (NoSuchEntityException $e) {
            throw new MissingRecordException((string)__('Customer %1 doesn\'t exist anymore', $ctx->getEntityId()));
        }
    }

    /**
     * Save just the profile. Magento saves each supplied address again, and an empty list deletes all of them.
     * Passing null leaves the address book alone, including changes made since the workflow read the customer.
     *
     * @param CustomerInterface $customer
     */
    protected function saveProfile($customer): void
    {
        $profile = clone $customer;
        $profile->setAddresses(null);
        $this->customerRepository->save($profile);
    }

    /**
     * "Jane Doe (jane@example.com)", for the texts of a test
     *
     * @param ExecutionContextInterface $ctx
     * @return string
     * @throws MissingRecordException
     */
    protected function customerName(ExecutionContextInterface $ctx): string
    {
        $customer = $this->loadCustomer($ctx);
        $name = trim($customer->getFirstname() . ' ' . $customer->getLastname());

        return $name === '' ? (string)$customer->getEmail() : sprintf('%s (%s)', $name, $customer->getEmail());
    }

    /**
     * The customer couldn't be saved
     *
     * When Magento rejects the data, another try gets the same answer. A lock
     * or a lost connection may be gone by then.
     *
     * @param \Exception $e
     * @return ActionResult
     */
    protected function notSaved(\Exception $e): ActionResult
    {
        return ActionResult::failure(
            (string)__('Couldn\'t save the customer: %1', $e->getMessage()),
            !$e instanceof LocalizedException
        );
    }

    /**
     * Whether the merchant ticked the "I understand" box of an irreversible action
     *
     * @param array<string, mixed> $config
     * @return bool
     */
    public function isConfirmed(array $config): bool
    {
        return in_array($config['confirm'] ?? null, [true, 1, '1', 'true'], true);
    }
}
