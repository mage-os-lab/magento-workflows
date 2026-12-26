<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsSales\Action\Order\AbstractOrderAction;

/**
 * order.clear_custom_field
 */
class ClearCustomField extends AbstractOrderAction implements SimulateableActionInterface
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderFieldManagementInterface $orderFields
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly OrderFieldManagementInterface $orderFields
    ) {
        parent::__construct($orderRepository);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.clear_custom_field';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string) __('Clear Custom Order Field');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string) __('Removes a value from "Custom Fields" on the order page.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [[
            'name' => 'name',
            'label' => (string) __('Name of the field'),
            'type' => 'text',
            'required' => true,
        ]];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $name = $this->stringConfig($config, 'name');
        if ($name === null) {
            return $this->missingConfig('name');
        }
        try {
            $isRemoved = $this->orderFields->remove($ctx->getEntityId(), $name);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        } catch (\Exception $e) {
            return ActionResult::failure((string) __('Couldn\'t remove the field: %1', $e->getMessage()), true);
        }
        return $isRemoved
            ? ActionResult::success()
            : ActionResult::skipped((string) __('The order has no custom field "%1"', $name));
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $name = $this->stringConfig($config, 'name');
        if ($name === null) {
            return $this->missingConfig('name');
        }
        return $this->simulated(
            (string) __('Remove "%1" from order %2', $name, $this->loadOrder($ctx)->getIncrementId())
        );
    }
}
