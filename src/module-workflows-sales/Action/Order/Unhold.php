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
 * order.unhold: releases the order. An order that isn't on hold is skipped, so a
 * second run is safe.
 */
class Unhold extends AbstractOrderAction implements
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
        return 'order.unhold';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Release Order from Hold');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Releases the order from hold and gives it back its earlier status.');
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
        return (string)__('Released from hold');
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        if (!$order->canUnhold()) {
            return $this->notPossible($order);
        }

        try {
            $order->unhold();
            $this->addReason($order, $config, (string)__('Released by the workflow "%1".', $this->workflowName($ctx)));
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t release order %1: %2', $order->getIncrementId(), $this->reason($e)),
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
        if (!$order->canUnhold()) {
            return $this->notPossible($order);
        }
        $this->rememberState($ctx, (clone $order)->unhold());

        return $this->simulated((string)__('Release order %1 from hold', $order->getIncrementId()));
    }

    /**
     * Nothing to do for an order in this status
     *
     * @param Order $order
     * @return ActionResult
     */
    private function notPossible(Order $order): ActionResult
    {
        return ActionResult::skipped((string)__(
            'Order %1 isn\'t on hold (status: %2)',
            $order->getIncrementId(),
            $order->getStatusLabel()
        ));
    }
}
