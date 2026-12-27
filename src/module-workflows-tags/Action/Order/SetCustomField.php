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
use MageOS\Tags\Model\OrderFieldManagement;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsSales\Action\Order\AbstractOrderAction;

/**
 * order.set_custom_field: a value under a name the merchant chose, shown on the order page
 */
class SetCustomField extends AbstractOrderAction implements SimulateableActionInterface, DescribesOutputInterface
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
        return 'order.set_custom_field';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string) __('Set Custom Order Field');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string) __('Stores a value under "Custom Fields" on the order page. Customers don\'t see it.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'name',
                'label' => (string) __('Name of the field'),
                'type' => 'text',
                'required' => true,
                'placeholder' => (string) __('Invoice number'),
                'help' => (string) __('Up to %1 characters. If the order has this field already, its value is replaced.', OrderFieldManagement::MAX_NAME_LENGTH),
            ],
            [
                'name' => 'value',
                'label' => (string) __('Value'),
                'type' => 'textarea',
                'required' => true,
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['value' => (string) __('Value')];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $name = $this->stringConfig($config, 'name');
        $value = $this->stringConfig($config, 'value');
        if ($name === null || $value === null) {
            return $this->missingConfig($name === null ? 'name' : 'value');
        }
        try {
            $this->orderFields->set($ctx->getEntityId(), $name, $value);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        } catch (\Exception $e) {
            return ActionResult::failure((string) __('Couldn\'t store the field: %1', $e->getMessage()), true);
        }
        return ActionResult::success(['value' => $value]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $name = $this->stringConfig($config, 'name');
        $value = $this->stringConfig($config, 'value');
        if ($name === null || $value === null) {
            return $this->missingConfig($name === null ? 'name' : 'value');
        }
        $order = $this->loadOrder($ctx);
        return $this->simulated(
            (string) __('Set "%1" to "%2" on order %3', $name, $value, $order->getIncrementId()),
            ['value' => $value]
        );
    }
}
