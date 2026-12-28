<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCustomer\Model\CustomerNote;
use MageOS\WorkflowsCustomer\Model\ExecutionPiiScrubber;
use MageOS\WorkflowsCustomer\Model\OpenCarts;

/**
 * customer.anonymize: removes the personal data from an account. No undo.
 *
 * The placeholder email can never receive mail (RFC 2606) and marks the account
 * as done, so a second run skips. Data in stored runs goes first: once the
 * email is gone, nobody could find it there anymore.
 *
 * With mage-os/workflows-newsletter installed, a plugin ends the newsletter
 * subscription before this action runs.
 */
class Anonymize extends AbstractCustomerAction implements SimulateableActionInterface, DescribesOutputInterface
{
    /** sprintf() with the customer ID */
    public const EMAIL_PATTERN = 'anonymized+%d@invalid.example';

    private const FIRSTNAME = 'Anonymized';
    private const LASTNAME = 'Customer';

    /**
     * @param CustomerRepositoryInterface $customerRepository
     * @param CustomerNote $note
     * @param ExecutionPiiScrubber $piiScrubber
     * @param OpenCarts $openCarts
     */
    public function __construct(
        CustomerRepositoryInterface $customerRepository,
        private readonly CustomerNote $note,
        private readonly ExecutionPiiScrubber $piiScrubber,
        private readonly OpenCarts $openCarts
    ) {
        parent::__construct($customerRepository);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'customer.anonymize';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Anonymize Customer');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__(
            'Removes the personal data from the customer account but keeps the account. This can\'t '
            . 'be undone.'
        );
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'confirm',
                'label' => (string)__('Yes, remove the personal data for good'),
                'type' => 'boolean',
                'required' => true,
                'help' => (string)__(
                    'Removes name, email, addresses, date of birth, gender, tax number, internal note and open '
                    . 'carts. Your own customer attributes stay, and so do orders, but with the placeholder '
                    . 'email: the customer gets no more emails about them. Later steps can\'t use the data anymore.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['email' => (string)__('Placeholder email')];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $customer = $this->prepare($ctx, $config);
        if ($customer instanceof ActionResult) {
            return $customer;
        }
        $customerId = $ctx->getEntityId();
        $placeholder = sprintf(self::EMAIL_PATTERN, $customerId);
        $email = (string)$customer->getEmail();

        try {
            $this->piiScrubber->scrubForCustomer($customerId, $email);
            $this->note->save($customerId, '');
            $this->openCarts->delete($customerId);

            $customer->setFirstname(self::FIRSTNAME);
            $customer->setLastname(self::LASTNAME);
            $customer->setEmail($placeholder);
            // Magento ignores null when it saves a customer, '' really clears the value
            $customer->setDob('');
            $customer->setTaxvat('');
            // @phpstan-ignore argument.type
            $customer->setGender('');
            $customer->setMiddlename('');
            $customer->setPrefix('');
            $customer->setSuffix('');
            $customer->setAddresses([]);
            $this->customerRepository->save($customer);
        } catch (\Exception $e) {
            return $this->notSaved($e);
        }
        // Stored runs are clean, this one is still in memory
        $this->piiScrubber->scrubContext($ctx, $email);

        return ActionResult::success([
            'customer_id' => $customerId,
            'email' => $placeholder,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $customer = $this->prepare($ctx, $config);
        return $customer instanceof ActionResult
            ? $customer
            : $this->simulated((string)__('Remove the personal data of %1 for good', $this->customerName($ctx)));
    }

    /**
     * The customer to anonymize, or why nothing happens
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return CustomerInterface|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config)
    {
        if (!$this->isConfirmed($config)) {
            return ActionResult::failure((string)__(
                'Nothing was removed. Turn on "Yes, remove the personal data for good" in this step first.'
            ));
        }
        $customer = $this->loadCustomer($ctx);
        return strtolower((string)$customer->getEmail()) === sprintf(self::EMAIL_PATTERN, $ctx->getEntityId())
            ? ActionResult::skipped((string)__('Customer %1 is already anonymized', $ctx->getEntityId()))
            : $customer;
    }
}
