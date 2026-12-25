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
 * order.cancel: cancels the order. Invoiced items stay; they need a credit memo.
 * A canceled order is skipped, so a second run is safe.
 */
class Cancel extends AbstractOrderAction implements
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
        return 'order.cancel';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Cancel Order');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Cancels everything on the order that hasn\'t been invoiced yet.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [$this->reasonField()];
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
        return ['state' => (string)__('Order state'), 'status' => (string)__('Order status')];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        return (string)__('Order canceled');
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
            if ($order->canUnhold()) {
                $order->unhold();
            }
            $order->cancel();
            $this->addReason($order, $config, (string)__('Canceled by the workflow "%1".', $this->workflowName($ctx)));
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t cancel order %1: %2', $order->getIncrementId(), $this->reason($e)),
                !$e instanceof LocalizedException
            );
        }
        return ActionResult::success(['state' => (string)$order->getState(), 'status' => (string)$order->getStatus()]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        $stop = $this->check($order);
        if ($stop !== null) {
            return $stop;
        }
        $isOnHold = $order->canUnhold();
        $this->rememberState(
            $ctx,
            (clone $order)->setState(Order::STATE_CANCELED)->setStatus(Order::STATE_CANCELED)
        );

        return $this->simulated($isOnHold
            ? (string)__('Release order %1 from hold and cancel it', $order->getIncrementId())
            : (string)__('Cancel order %1', $order->getIncrementId()));
    }

    /**
     * Why the order can't be canceled, or null. One that is on hold is released first, as a person would do.
     *
     * @param Order $order
     * @return ActionResult|null
     */
    private function check(Order $order): ?ActionResult
    {
        if ($order->getState() === Order::STATE_CANCELED) {
            return ActionResult::skipped((string)__('Order %1 is already canceled', $order->getIncrementId()));
        }
        $released = clone $order;
        if ($released->canUnhold()) {
            $released->unhold();
        }
        if ($released->canCancel()) {
            return null;
        }
        return ActionResult::failure((float)$order->getTotalPaid() > (float)$order->getTotalRefunded()
            ? (string)__(
                'Order %1 can\'t be canceled, because it is already paid (status: %2). Refund it instead.',
                $order->getIncrementId(),
                $order->getStatusLabel()
            )
            : (string)__(
                'Order %1 can\'t be canceled any more (status: %2).',
                $order->getIncrementId(),
                $order->getStatusLabel()
            ));
    }
}
