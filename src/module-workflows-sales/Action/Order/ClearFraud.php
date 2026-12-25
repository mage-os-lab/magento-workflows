<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Config as OrderConfig;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * order.clear_fraud: undoes order.flag_fraud, and removes the status
 * "Suspected Fraud" that a payment method set.
 */
class ClearFraud extends AbstractOrderAction implements SimulateableActionInterface, DescribesOutputInterface
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderConfig $orderConfig
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly OrderConfig $orderConfig,
        ?SimulatedChanges $simulatedChanges = null
    ) {
        parent::__construct($orderRepository, $simulatedChanges);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.clear_fraud';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Clear Suspected Fraud');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Removes the status "Suspected Fraud" and releases the order from hold.');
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
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        if ($order->getStatus() !== Order::STATUS_FRAUD) {
            return ActionResult::skipped((string)__('Order %1 isn\'t flagged as fraud', $order->getIncrementId()));
        }

        try {
            $this->clear($order);
            $order->addCommentToStatusHistory(
                (string)__('Suspected fraud cleared by the workflow "%1".', $this->workflowName($ctx))
            );
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t clear order %1: %2', $order->getIncrementId(), $this->reason($e)),
                !$e instanceof LocalizedException
            );
        }
        return ActionResult::success(['status' => (string)$order->getStatus()]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        if ($order->getStatus() !== Order::STATUS_FRAUD) {
            return ActionResult::skipped((string)__('Order %1 isn\'t flagged as fraud', $order->getIncrementId()));
        }
        $this->rememberState($ctx, $this->clear(clone $order));

        return $this->simulated((string)__('Clear order %1 from suspected fraud', $order->getIncrementId()));
    }

    /**
     * Back to the state before the suspicion
     *
     * @param Order $order
     * @return Order
     */
    private function clear(Order $order): Order
    {
        if ($order->canUnhold()) {
            $order->unhold();
        }
        if ($order->getStatus() === Order::STATUS_FRAUD) {
            $order->setStatus($this->orderConfig->getStateDefaultStatus((string)$order->getState()));
        }
        return $order;
    }
}
