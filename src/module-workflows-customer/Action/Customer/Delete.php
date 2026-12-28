<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCustomer\Model\ExecutionPiiScrubber;
use MageOS\WorkflowsCustomer\Model\OpenCarts;

/**
 * customer.delete: deletes the customer account. Has its own permission, needs
 * a confirmation, and keeps customers with orders unless told otherwise.
 */
class Delete extends AbstractCustomerAction implements SimulateableActionInterface, DescribesOutputInterface
{
    private const SECURE_AREA = 'isSecureArea';

    /**
     * @param CustomerRepositoryInterface $customerRepository
     * @param OrderRepositoryInterface $orderRepository
     * @param SearchCriteriaBuilder $searchCriteriaBuilder
     * @param Registry $registry
     * @param ExecutionPiiScrubber $piiScrubber
     * @param OpenCarts $openCarts
     */
    public function __construct(
        CustomerRepositoryInterface $customerRepository,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly Registry $registry,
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
        return 'customer.delete';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Delete Customer');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Deletes the customer account with its addresses and open carts. This can\'t be undone.');
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): ?string
    {
        return 'MageOS_Workflows::action_customer_delete';
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'confirm',
                'label' => (string)__('Yes, delete the customer for good'),
                'type' => 'boolean',
                'required' => true,
                'help' => (string)__(
                    'Later steps can\'t use the customer\'s data anymore, so make this the last step.'
                ),
            ],
            [
                'name' => 'keep_with_orders',
                'label' => (string)__('Keep customers who have placed an order'),
                'type' => 'boolean',
                'required' => false,
                'default' => true,
                'help' => (string)__('If you turn this off, their orders stay but no longer belong to an account.'),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['customer_id' => (string)__('Customer ID')];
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

        // Magento only deletes customers inside a "secure area"
        $wasSecure = $this->registry->registry(self::SECURE_AREA);
        $this->registry->unregister(self::SECURE_AREA);
        $this->registry->register(self::SECURE_AREA, true);
        try {
            $this->customerRepository->deleteById($ctx->getEntityId());
        } catch (NoSuchEntityException $e) {
            return $this->alreadyGone($ctx);
        } catch (LocalizedException $e) {
            return ActionResult::failure((string)__('Couldn\'t delete the customer: %1', $e->getMessage()));
        } catch (\Exception $e) {
            return ActionResult::failure((string)__('Couldn\'t delete the customer: %1', $e->getMessage()), true);
        } finally {
            $this->registry->unregister(self::SECURE_AREA);
            $this->registry->register(self::SECURE_AREA, $wasSecure);
        }

        // Stored runs were cleaned on delete, this one is still in memory
        $this->piiScrubber->scrubContext($ctx, (string)$customer->getEmail());
        $this->openCarts->delete($ctx->getEntityId());

        return ActionResult::success(['customer_id' => $ctx->getEntityId()]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $customer = $this->prepare($ctx, $config);
        return $customer instanceof ActionResult
            ? $customer
            : $this->simulated((string)__('Delete %1 for good', $this->customerName($ctx)));
    }

    /**
     * The customer to delete, or why they are kept
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return CustomerInterface|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config)
    {
        if (!$this->isConfirmed($config)) {
            return ActionResult::failure((string)__(
                'Nothing was deleted. Turn on "Yes, delete the customer for good" in this step first.'
            ));
        }
        try {
            $customer = $this->customerRepository->getById($ctx->getEntityId());
        } catch (NoSuchEntityException $e) {
            return $this->alreadyGone($ctx);
        }
        if (!$this->boolConfig($config, 'keep_with_orders', true)) {
            return $customer;
        }
        $criteria = $this->searchCriteriaBuilder
            ->addFilter('customer_id', $ctx->getEntityId())
            ->setPageSize(1)
            ->create();

        return $this->orderRepository->getList($criteria)->getTotalCount() > 0
            ? ActionResult::skipped((string)__('Customer %1 has placed orders and is kept', $ctx->getEntityId()))
            : $customer;
    }

    /**
     * Running twice is fine: the first run did the job
     *
     * @param ExecutionContextInterface $ctx
     * @return ActionResult
     */
    private function alreadyGone(ExecutionContextInterface $ctx): ActionResult
    {
        return ActionResult::skipped((string)__('Customer %1 is already deleted', $ctx->getEntityId()));
    }
}
