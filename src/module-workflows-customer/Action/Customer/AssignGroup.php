<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCustomer\Model\Option\CustomerGroupOptionSource;

/**
 * customer.assign_group: moves the customer into a group.
 */
class AssignGroup extends AbstractCustomerAction implements SimulateableActionInterface, DescribesOutputInterface
{
    /** "NOT LOGGED IN" is for visitors, an account can't be in it */
    private const VISITORS = 0;

    /**
     * @param CustomerRepositoryInterface $customerRepository
     * @param GroupRepositoryInterface $groupRepository
     * @param CustomerGroupOptionSource $groupOptionSource
     */
    public function __construct(
        CustomerRepositoryInterface $customerRepository,
        private readonly GroupRepositoryInterface $groupRepository,
        private readonly CustomerGroupOptionSource $groupOptionSource
    ) {
        parent::__construct($customerRepository);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'customer.assign_group';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Change Customer Group');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Moves the customer into another group, for example to give them other prices.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'group_id',
                'label' => (string)__('New group'),
                'type' => 'select',
                'required' => true,
                'step_title' => (string)__('Change Customer Group to %1'),
                'options' => array_values(array_filter(
                    $this->groupOptionSource->fetch(),
                    static fn (array $option): bool => (int)$option['value'] !== self::VISITORS
                )),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'group_code' => (string)__('New group'),
            'previous_group_code' => (string)__('Previous group'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$customer, $group] = $prepared;
        $previousGroupId = (int)$customer->getGroupId();

        try {
            $customer->setGroupId((int)$group->getId());
            $this->saveProfile($customer);
        } catch (\Exception $e) {
            return $this->notSaved($e);
        }

        return ActionResult::success([
            'previous_group_id' => $previousGroupId,
            'previous_group_code' => $this->groupName($previousGroupId),
            'group_id' => (int)$group->getId(),
            'group_code' => (string)$group->getCode(),
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$customer, $group] = $prepared;
        return $this->simulated((string)__(
            'Move %1 from the group "%2" to "%3"',
            $this->customerName($ctx),
            $this->groupName((int)$customer->getGroupId()),
            $group->getCode()
        ));
    }

    /**
     * The customer and the new group, or why nothing has to change
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{CustomerInterface, GroupInterface}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $groupId = $this->intConfig($config, 'group_id');
        if ($groupId === null || $groupId === self::VISITORS) {
            return ActionResult::failure((string)__('Choose a customer group in this step'));
        }
        try {
            $group = $this->groupRepository->getById($groupId);
        } catch (NoSuchEntityException $e) {
            return ActionResult::failure((string)__('The customer group %1 doesn\'t exist anymore', $groupId));
        }
        $customer = $this->loadCustomer($ctx);
        return (int)$customer->getGroupId() === $groupId
            ? ActionResult::skipped((string)__('The customer is already in the group "%1"', $group->getCode()))
            : [$customer, $group];
    }

    /**
     * Name of a group, '' if it was deleted
     *
     * @param int $groupId
     * @return string
     */
    private function groupName(int $groupId): string
    {
        try {
            return (string)$this->groupRepository->getById($groupId)->getCode();
        } catch (NoSuchEntityException $e) {
            return '';
        }
    }
}
