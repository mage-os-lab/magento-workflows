<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * order.clear_field: empties one of the fields in OrderFields.
 */
class ClearField extends AbstractFieldAction implements SimulateableActionInterface, DescribesOutputInterface
{
    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.clear_field';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Clear Order Field');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Removes a text from the order, such as the note for the customer.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [$this->fieldSelect()];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['previous_value' => (string)__('Removed text')];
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
        [$order, $field] = $prepared;
        $previous = $order->getData($field);

        try {
            $order->setData($field, null);
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t change order %1: %2', $order->getIncrementId(), $this->reason($e)),
                !$e instanceof LocalizedException
            );
        }
        return ActionResult::success(['field' => $field, 'previous_value' => $previous]);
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
        [$order, $field] = $prepared;
        return $this->simulated((string)__(
            'Remove "%1" from order %2',
            $this->orderFields->getLabel($field),
            $order->getIncrementId()
        ));
    }

    /**
     * What to clear, or why there is nothing to clear
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{Order, string}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $field = $this->chosenField($config);
        if ($field instanceof ActionResult) {
            return $field;
        }
        $order = $this->loadOrder($ctx);
        if ((string)$order->getData($field) === '') {
            return ActionResult::skipped((string)__(
                '"%1" of order %2 is already empty',
                $this->orderFields->getLabel($field),
                $order->getIncrementId()
            ));
        }
        return [$order, $field];
    }
}
