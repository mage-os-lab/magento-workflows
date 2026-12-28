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
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsSales\Model\Option\OrderStatusOptionSource;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * order.change_status: sets another status within the order's current state.
 *
 * Magento assigns statuses to states. A status of another state is a final
 * failure: moving an order on is up to the invoice, shipment, cancel and hold
 * actions, which also do the work behind it.
 */
class ChangeStatus extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    SummarizesResultInterface
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderConfig $orderConfig
     * @param OrderStatusOptionSource $statusOptionSource
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly OrderConfig $orderConfig,
        private readonly OrderStatusOptionSource $statusOptionSource,
        ?SimulatedChanges $simulatedChanges = null
    ) {
        parent::__construct($orderRepository, $simulatedChanges);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.change_status';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Change Order Status');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Gives the order another status, for example one your team uses while packing.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'status',
                'label' => (string)__('New status'),
                'type' => 'select',
                'required' => true,
                'step_title' => (string)__('Change Order Status to %1'),
                'options' => $this->statusOptionSource->fetch(),
                'help' => (string)__(
                    'Works for statuses that fit the order\'s progress. To invoice, ship, cancel or hold an order, '
                    . 'use the action for it.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'status' => (string)__('New status'),
            'previous_status' => (string)__('Previous status'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        $status = (string)($output['status'] ?? '');

        return $status === '' ? '' : (string)__('Status changed to "%1"', $this->getStatusName($status));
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
        [$order, $status] = $prepared;
        $previousStatus = (string)$order->getStatus();

        try {
            $order->addCommentToStatusHistory(
                (string)__('Status changed by the workflow "%1".', $this->workflowName($ctx)),
                $status
            );
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__(
                    'Couldn\'t change the status of order %1: %2',
                    $order->getIncrementId(),
                    $this->reason($e)
                ),
                !$e instanceof LocalizedException
            );
        }

        return ActionResult::success(['previous_status' => $previousStatus, 'status' => $status]);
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
        [$order, $status] = $prepared;
        $this->rememberState($ctx, (clone $order)->setStatus($status));

        return $this->simulated((string)__(
            'Change the status of order %1 from "%2" to "%3"',
            $order->getIncrementId(),
            $order->getStatusLabel(),
            $this->orderConfig->getStatusLabel($status)
        ), ['previous_status' => (string)$order->getStatus(), 'status' => $status]);
    }

    /**
     * The order and its new status, or why it can't change
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{Order, string}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $status = $this->stringConfig($config, 'status');
        if ($status === null) {
            return $this->missingConfig('status');
        }
        $order = $this->loadOrder($ctx);
        if ($order->getStatus() === $status) {
            return ActionResult::skipped((string)__(
                'Order %1 already has the status "%2"',
                $order->getIncrementId(),
                $order->getStatusLabel()
            ));
        }
        $allowed = $this->orderConfig->getStateStatuses((string)$order->getState());
        if (!isset($allowed[$status])) {
            return ActionResult::failure((string)__(
                'Order %1 can\'t get the status "%2" while it is "%3". Possible now: %4.',
                $order->getIncrementId(),
                $this->getStatusName($status),
                $order->getStatusLabel(),
                implode(', ', array_map('strval', $allowed))
            ));
        }
        return [$order, $status];
    }

    /**
     * A status that was deleted has no label
     *
     * @param string $status
     * @return string
     */
    private function getStatusName(string $status): string
    {
        return (string)$this->orderConfig->getStatusLabel($status) ?: $status;
    }
}
