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
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * order.flag_fraud: puts the order on hold with the status "Suspected Fraud".
 *
 * Magento itself moves such orders to "payment review", but then only the
 * payment method can release them, and most can't. An order on hold can be
 * released with "Unhold" on the order page. Orders already in payment review
 * stay there.
 */
class FlagFraud extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface,
    SummarizesResultInterface
{
    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.flag_fraud';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Flag Order as Suspected Fraud');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__(
            'Puts the order on hold with the status "Suspected Fraud", so nobody invoices or ships it by mistake.'
        );
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'help' => (string)__(
                    'Added to the order\'s comments for your team. Customers don\'t see it, '
                    . 'but they see the order status in their account.'
                ),
            ] + $this->reasonField(),
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['reason' => self::MESSAGE];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['status' => (string)__('Order status')];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        return (string)__('Flagged as suspected fraud');
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        $stop = $this->check($order);
        if ($stop !== null) {
            return $stop;
        }

        try {
            if ($order->canHold()) {
                $order->hold();
            }
            $order->setStatus(Order::STATUS_FRAUD);
            $this->addReason(
                $order,
                $config,
                (string)__('Flagged as suspected fraud by the workflow "%1".', $this->workflowName($ctx))
            );
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t flag order %1: %2', $order->getIncrementId(), $this->reason($e)),
                !$e instanceof LocalizedException
            );
        }
        return ActionResult::success(['status' => Order::STATUS_FRAUD]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        $stop = $this->check($order);
        if ($stop === null) {
            $flagged = clone $order;
            $flagged = $flagged->canHold() ? $flagged->hold() : $flagged;
            $this->rememberState($ctx, $flagged->setStatus(Order::STATUS_FRAUD));
        }
        return $stop ?? $this->simulated((string)__(
            'Flag order %1 as suspected fraud and put it on hold',
            $order->getIncrementId()
        ));
    }

    /**
     * Why the order can't be flagged, or null
     *
     * @param Order $order
     * @return ActionResult|null
     */
    private function check(Order $order): ?ActionResult
    {
        $stopped = in_array($order->getState(), [Order::STATE_HOLDED, Order::STATE_PAYMENT_REVIEW], true);
        if ($stopped && $order->getStatus() === Order::STATUS_FRAUD) {
            return ActionResult::skipped((string)__('Order %1 is already flagged', $order->getIncrementId()));
        }
        if (!$stopped && !$order->canHold()) {
            return ActionResult::failure((string)__(
                'Order %1 can\'t be stopped any more (status: %2).',
                $order->getIncrementId(),
                $order->getStatusLabel()
            ));
        }
        return null;
    }
}
