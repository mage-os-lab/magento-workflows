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
 * order.hold: puts the order on hold. An order on hold is skipped, so a second
 * run is safe.
 */
class Hold extends AbstractOrderAction implements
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
        return 'order.hold';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Hold Order');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Puts the order on hold, so it can\'t be invoiced, shipped or canceled.');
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
        return (string)__('Put on hold');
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
            $order->hold();
            $this->addReason(
                $order,
                $config,
                (string)__('Put on hold by the workflow "%1".', $this->workflowName($ctx))
            );
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t put order %1 on hold: %2', $order->getIncrementId(), $this->reason($e)),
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
        if ($stop === null) {
            $this->rememberState($ctx, (clone $order)->hold());
        }
        return $stop ?? $this->simulated((string)__('Put order %1 on hold', $order->getIncrementId()));
    }

    /**
     * Why the order can't be put on hold, or null
     *
     * @param Order $order
     * @return ActionResult|null
     */
    private function check(Order $order): ?ActionResult
    {
        if ($order->getState() === Order::STATE_HOLDED) {
            return ActionResult::skipped((string)__('Order %1 is already on hold', $order->getIncrementId()));
        }
        return $order->canHold() ? null : ActionResult::failure((string)__(
            'Order %1 can\'t be put on hold any more (status: %2).',
            $order->getIncrementId(),
            $order->getStatusLabel()
        ));
    }
}
