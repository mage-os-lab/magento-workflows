<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * Shared plumbing for sales_order actions: loading the order model behind
 * the execution's entity id with uniform not-found handling.
 */
abstract class AbstractOrderAction extends AbstractAction
{
    /** What decides about the next steps with an order */
    private const STATE_FIELDS = ['state', 'status', 'hold_before_state', 'hold_before_status'];

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param SimulatedChanges|null $simulatedChanges what the steps before would have done in a test
     */
    public function __construct(
        protected readonly OrderRepositoryInterface $orderRepository,
        protected readonly ?SimulatedChanges $simulatedChanges = null
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getGroup(): string
    {
        return (string)__('Sales');
    }

    /**
     * @inheritDoc
     */
    public function getApplicableEntities(): array
    {
        return ['sales_order'];
    }

    /**
     * The order the workflow runs on, or the one of the current item. In a test it's a copy in the state that the
     * steps before would have given it.
     *
     * @param ExecutionContextInterface $ctx
     * @return Order
     * @throws MissingRecordException
     */
    protected function loadOrder(ExecutionContextInterface $ctx): Order
    {
        try {
            $order = $this->orderRepository->get($ctx->getEntityId());
        } catch (NoSuchEntityException $e) {
            throw new MissingRecordException((string)__('Order %1 not found', $ctx->getEntityId()));
        }
        if (!$order instanceof Order) {
            throw new \LogicException('Unexpected order implementation returned by repository');
        }
        if (!$ctx->isSimulation()) {
            return $order;
        }
        $order = clone $order;
        $changed = $this->simulatedChanges?->getFields($ctx, 'sales_order', (int)$order->getEntityId()) ?? [];
        foreach ($changed as $field => $value) {
            $order->setData($field, $value);
        }
        return $order;
    }

    /**
     * Tell the next steps of a test in which state this one would leave the order
     *
     * @param ExecutionContextInterface $ctx
     * @param Order $order
     * @return void
     */
    protected function rememberState(ExecutionContextInterface $ctx, Order $order): void
    {
        $state = [];
        foreach (self::STATE_FIELDS as $field) {
            $state[$field] = $order->getData($field);
        }
        $this->simulatedChanges?->setFields($ctx, 'sales_order', (int)$order->getEntityId(), $state);
    }

    /**
     * Tell the next steps of a test that no field of the order changes, for example because this one only sends it
     *
     * @param ExecutionContextInterface $ctx
     * @return void
     */
    protected function rememberNoChange(ExecutionContextInterface $ctx): void
    {
        $this->simulatedChanges?->setFields($ctx, 'sales_order', (int)$ctx->getEntityId(), []);
    }

    /**
     * Tell the next steps of a test that this one would create an invoice, a shipment or a credit memo
     *
     * @param ExecutionContextInterface $ctx
     * @param Order $order
     * @param string $type invoice, shipment or creditmemo
     * @return void
     */
    protected function rememberDocument(ExecutionContextInterface $ctx, Order $order, string $type): void
    {
        $this->simulatedChanges?->set($ctx, $this->changeName($type, $order), true);
    }

    /**
     * Whether an earlier step of a test would have created an invoice, a shipment or a credit memo
     *
     * @param ExecutionContextInterface $ctx
     * @param Order $order
     * @param string $type invoice, shipment or creditmemo
     * @return bool
     */
    protected function wouldHaveDocument(ExecutionContextInterface $ctx, Order $order, string $type): bool
    {
        return $ctx->isSimulation()
            && $this->simulatedChanges?->get($ctx, $this->changeName($type, $order)) !== null;
    }

    /**
     * Name of something that a test changes on an order
     *
     * @param string $what
     * @param Order $order
     * @return string
     */
    private function changeName(string $what, Order $order): string
    {
        return $what . ' of order ' . $order->getEntityId();
    }

    /**
     * Why nothing can be invoiced, shipped or refunded in the state of the order, or null
     *
     * @param Order $order
     * @return string|null
     */
    protected function getObstacle(Order $order): ?string
    {
        return match ($order->getState()) {
            Order::STATE_HOLDED => (string)__(
                'Order %1 is on hold. Add the step "Release Order from Hold" before this one.',
                $order->getIncrementId()
            ),
            Order::STATE_PAYMENT_REVIEW => (string)__(
                'The payment of order %1 is still under review.',
                $order->getIncrementId()
            ),
            Order::STATE_CANCELED => (string)__('Order %1 is canceled.', $order->getIncrementId()),
            default => null,
        };
    }

    /**
     * The invoice, shipment or credit memo that started the workflow, otherwise the order's latest one
     *
     * @param ExecutionContextInterface $ctx
     * @param string $type invoice, shipment or creditmemo
     * @param array<int|string, mixed> $documents ID => document
     * @return mixed
     */
    protected function currentDocument(ExecutionContextInterface $ctx, string $type, array $documents)
    {
        $started = (int)($ctx->getTrigger()[$type]['entity_id'] ?? 0);
        ksort($documents);

        return $documents[$started] ?? (end($documents) ?: null);
    }

    /**
     * Text field for the comment an action leaves on the order
     *
     * @return array<string, mixed>
     */
    protected function reasonField(): array
    {
        return [
            'name' => 'reason',
            'label' => (string)__('Reason'),
            'type' => 'textarea',
            'required' => false,
            'help' => (string)__('Added to the order\'s comments for your team. Customers don\'t see it.'),
        ];
    }

    /**
     * Tell the team on the order page what happened, which workflow did it and why
     *
     * @param Order $order
     * @param array<string, mixed> $config
     * @param string $what
     * @return void
     */
    protected function addReason(Order $order, array $config, string $what): void
    {
        $order->addCommentToStatusHistory(trim($what . ' ' . $this->stringConfig($config, 'reason', '')));
    }

    /**
     * Name of the running workflow
     *
     * @param ExecutionContextInterface $ctx
     * @return string
     */
    protected function workflowName(ExecutionContextInterface $ctx): string
    {
        return (string)($ctx->getWorkflow()['name'] ?? '');
    }

    /**
     * Magento's reason as a sentence, without its technical heading
     *
     * @param \Throwable $e
     * @return string
     */
    protected function reason(\Throwable $e): string
    {
        $reason = trim((string)preg_replace('/^.*Validation Error\(s\):\s*/s', '', $e->getMessage()));
        return preg_match('/[.!?]$/', $reason) ? $reason : $reason . '.';
    }
}
