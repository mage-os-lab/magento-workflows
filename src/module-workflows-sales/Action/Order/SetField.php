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
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * order.set_field: writes a text into one of the fields in OrderFields.
 */
class SetField extends AbstractFieldAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.set_field';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Set Order Field');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Changes a text on the order, such as the note for the customer.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            $this->fieldSelect(),
            [
                'name' => 'value',
                'label' => (string)__('New text'),
                'type' => 'textarea',
                'required' => true,
                'help' => (string)__('Replaces the current text. The note for the customer appears in order emails.'),
            ],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['value' => self::MESSAGE];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'value' => (string)__('New text'),
            'previous_value' => (string)__('Text before the change'),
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
        [$order, $field, $value] = $prepared;
        $previous = $order->getData($field);

        try {
            $order->setData($field, $value);
            if ($field === 'customer_note') {
                // Without this, order emails leave the note out
                $order->setData('customer_note_notify', 1);
            }
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t change order %1: %2', $order->getIncrementId(), $this->reason($e)),
                !$e instanceof LocalizedException
            );
        }
        return ActionResult::success(['field' => $field, 'value' => $value, 'previous_value' => $previous]);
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
        [$order, $field, $value] = $prepared;
        return $this->simulated((string)__(
            'Set "%1" of order %2 to "%3"',
            $this->orderFields->getLabel($field),
            $order->getIncrementId(),
            $value
        ));
    }

    /**
     * What to change, or why there is nothing to change
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{Order, string, string}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $field = $this->chosenField($config);
        if ($field instanceof ActionResult) {
            return $field;
        }
        $value = $this->stringConfig($config, 'value');
        if ($value === null) {
            return ActionResult::skipped((string)__('There\'s no new text. Use "Clear Order Field" to remove one.'));
        }
        $order = $this->loadOrder($ctx);
        if ((string)$order->getData($field) === $value) {
            return ActionResult::skipped((string)__('Order %1 already has this text', $order->getIncrementId()));
        }
        $max = $this->orderFields->getMaxLength($order, $field);
        if ($max !== null && mb_strlen($value) > $max) {
            return ActionResult::failure((string)__(
                '"%1" can have at most %2 characters, but the new text has %3',
                $this->orderFields->getLabel($field),
                $max,
                mb_strlen($value)
            ));
        }
        return [$order, $field, $value];
    }
}
