<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsSales\Model\OrderFields;

/**
 * Shared by the actions that change one field of the order.
 */
abstract class AbstractFieldAction extends AbstractOrderAction
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderFields $orderFields
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        protected readonly OrderFields $orderFields
    ) {
        parent::__construct($orderRepository);
    }

    /**
     * The select with the fields a workflow may change
     *
     * @return array<string, mixed>
     */
    protected function fieldSelect(): array
    {
        return [
            'name' => 'field',
            'label' => (string)__('Field'),
            'type' => 'select',
            'required' => true,
            'help' => (string)__('Prices, addresses and the status can\'t be changed here.'),
            'options' => $this->orderFields->getOptions(),
        ];
    }

    /**
     * Code of the chosen field, or a final failure
     *
     * @param array<string, mixed> $config
     * @return string|ActionResult
     */
    protected function chosenField(array $config): string|ActionResult
    {
        $field = $this->stringConfig($config, 'field');
        if ($field === null) {
            return ActionResult::failure((string)__('Choose a field in this step'));
        }
        if ($this->orderFields->getLabel($field) === null) {
            return ActionResult::failure((string)__('Workflows can\'t change the order field "%1"', $field));
        }
        return $field;
    }
}
