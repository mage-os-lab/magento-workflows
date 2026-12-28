<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\Data\CreditmemoItemCreationInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Api\RefundOrderInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoDocumentFactory;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\WorkflowsSales\Model\OrderLock;
use MageOS\WorkflowsSales\Model\OrderMailer;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * order.create_creditmemo: records a refund, offline (no payment provider call).
 *
 *  - full: everything that is still refundable, with items and shipping
 *  - percent, fixed: an amount without items, never more than what is left
 *
 * Amounts are in the currency of the order.
 */
class CreateCreditmemo extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    SummarizesResultInterface
{
    private const MODE_FULL = 'full';
    private const MODE_PERCENT = 'percent';
    private const MODE_FIXED = 'fixed';

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param RefundOrderInterface $refundOrder
     * @param CreditmemoRepositoryInterface $creditmemoRepository
     * @param CreditmemoCreationArgumentsInterfaceFactory $argumentsFactory
     * @param CreditmemoItemCreationInterfaceFactory $itemFactory
     * @param CreditmemoDocumentFactory $documentFactory
     * @param OnceGuard $onceGuard
     * @param OrderMailer $mailer
     * @param OrderLock $orderLock
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly RefundOrderInterface $refundOrder,
        private readonly CreditmemoRepositoryInterface $creditmemoRepository,
        private readonly CreditmemoCreationArgumentsInterfaceFactory $argumentsFactory,
        private readonly CreditmemoItemCreationInterfaceFactory $itemFactory,
        private readonly CreditmemoDocumentFactory $documentFactory,
        private readonly OnceGuard $onceGuard,
        private readonly OrderMailer $mailer,
        private readonly OrderLock $orderLock,
        ?SimulatedChanges $simulatedChanges = null
    ) {
        parent::__construct($orderRepository, $simulatedChanges);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.create_creditmemo';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Create Credit Memo');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__(
            'Records a refund on the order. The money itself has to be sent back '
            . 'through your payment provider.'
        );
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'mode',
                'label' => (string)__('Refund'),
                'type' => 'select',
                'required' => true,
                'default' => self::MODE_FULL,
                'options' => [
                    ['value' => self::MODE_FULL, 'label' => (string)__('Everything that is left')],
                    ['value' => self::MODE_PERCENT, 'label' => (string)__('A percentage of what was paid')],
                    ['value' => self::MODE_FIXED, 'label' => (string)__('A fixed amount')],
                ],
                'help' => (string)__('A percentage or fixed amount is refunded without returning any items.'),
            ],
            [
                'name' => 'percent',
                'label' => (string)__('Percentage'),
                'type' => 'text',
                'kind' => 'number',
                'required' => true,
                'placeholder' => '10',
                'depends' => ['mode' => [self::MODE_PERCENT]],
            ],
            [
                'name' => 'amount',
                'label' => (string)__('Amount'),
                'type' => 'text',
                'kind' => 'money',
                'required' => true,
                'placeholder' => '15.00',
                'help' => (string)__('In the currency of the order.'),
                'depends' => ['mode' => [self::MODE_FIXED]],
            ],
            [
                'name' => 'notify',
                'label' => (string)__('Send the credit memo email to the customer'),
                'type' => 'boolean',
                'required' => false,
                'default' => false,
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'creditmemo_increment_id' => (string)__('Credit memo number'),
            'refund_amount' => (string)__('Refunded amount'),
            'creditmemo_id' => (string)__('Credit memo ID'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        $number = (string)($output['creditmemo_increment_id'] ?? '');

        return (string)($number === '' ? __('Credit memo created') : __('Credit memo %1 created', $number));
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->orderLock->with($this->loadOrder($ctx), fn () => $this->createCreditmemo($ctx, $config));
    }

    /**
     * Refund the amount this step asks for
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return ActionResultInterface
     */
    private function createCreditmemo(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$order, $amount] = $prepared;

        try {
            $creditmemoId = $this->onceGuard->once(
                $ctx,
                $this->stepKey($ctx),
                fn (): int => $this->refund($order, $amount)
            );
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t refund order %1: %2', $order->getIncrementId(), $this->reason($e)),
                !$e instanceof LocalizedException
            );
        }
        if ($creditmemoId === null) {
            return ActionResult::skipped((string)__('This step already created the refund'));
        }

        /** @var Creditmemo $creditmemo */
        $creditmemo = $this->creditmemoRepository->get($creditmemoId);
        $output = [
            'creditmemo_id' => $creditmemoId,
            'creditmemo_increment_id' => (string)$creditmemo->getIncrementId(),
            'refund_amount' => (float)$creditmemo->getGrandTotal(),
        ];
        if ($this->boolConfig($config, 'notify')) {
            $output['notified'] = $this->mailer->sendDocument($creditmemo);
            if (!$output['notified']) {
                return ActionResult::failure(
                    (string)__('The credit memo was created, but the email couldn\'t be sent.'),
                    false,
                    $output
                );
            }
        }
        return ActionResult::success($output);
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
        [$order, $amount] = $prepared;
        $this->rememberDocument($ctx, $order, 'creditmemo');

        return $this->simulated($amount === null
            ? (string)__('Refund everything that is left on order %1', $order->getIncrementId())
            : (string)__(
                'Refund %1 on order %2',
                $order->getOrderCurrencyCode() . ' ' . number_format($amount, 2, '.', ''),
                $order->getIncrementId()
            ));
    }

    /**
     * The order and the amount to refund (null for everything), or why there is nothing to do
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{Order, float|null}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $mode = $this->stringConfig($config, 'mode', self::MODE_FULL);
        $number = null;
        if ($mode === self::MODE_PERCENT) {
            $number = $this->number($config, 'percent');
            if ($number === null || $number > 100) {
                return ActionResult::failure((string)__('Enter a percentage between 1 and 100 in this step'));
            }
        } elseif ($mode === self::MODE_FIXED) {
            $number = $this->number($config, 'amount');
            if ($number === null) {
                return ActionResult::failure((string)__('Enter an amount above zero, such as 15.00, in this step'));
            }
        } elseif ($mode !== self::MODE_FULL) {
            return ActionResult::failure((string)__('Choose what to refund in this step'));
        }

        $order = $this->loadOrder($ctx);
        $paid = (float)$order->getTotalPaid();
        $left = round($paid - (float)$order->getTotalRefunded(), 2);
        if (!$order->canCreditmemo() || $left <= 0 || $this->baseLeft($order) <= 0) {
            $obstacle = $left > 0 ? $this->getObstacle($order) : null;
            if ($obstacle !== null) {
                return ActionResult::failure($obstacle);
            }
            return ActionResult::skipped($paid > 0
                ? (string)__('Order %1 is already refunded', $order->getIncrementId())
                : (string)__('Order %1 isn\'t paid, so there is nothing to refund', $order->getIncrementId()));
        }
        if ($number === null) {
            return [$order, null];
        }
        $amount = $mode === self::MODE_PERCENT ? round($paid * $number / 100, 2) : round($number, 2);
        return $amount > 0
            ? [$order, min($amount, $left)]
            : ActionResult::skipped((string)__('The amount to refund on order %1 is zero', $order->getIncrementId()));
    }

    /**
     * Create the credit memo; the email follows when it is stored
     *
     * @param Order $order
     * @param float|null $amount null for everything that is left
     * @return int credit memo ID
     */
    private function refund(Order $order, ?float $amount): int
    {
        $arguments = $this->argumentsFactory->create();
        $items = [];
        if ($amount === null) {
            // Items and shipping cost more than what is left when an amount was refunded before
            $total = (float)$this->documentFactory->createFromOrder($order)->getBaseGrandTotal();
            $arguments->setAdjustmentNegative(max(0.0, round($total - $this->baseLeft($order), 2)));
        } else {
            // Magento reads an empty item list as "all items"
            $items = $this->noItems($order);
            $arguments->setShippingAmount(0)->setAdjustmentPositive($this->toBaseCurrency($order, $amount));
        }
        return (int)$this->refundOrder->execute(
            (int)$order->getEntityId(),
            $items,
            false,
            false,
            null,
            $arguments
        );
    }

    /**
     * Item list that refunds no items at all
     *
     * @param Order $order
     * @return array<int|string, mixed>
     */
    private function noItems(Order $order): array
    {
        $items = [];
        foreach ($order->getAllItems() as $orderItem) {
            if (!$orderItem->isDummy()) {
                $items[] = $this->itemFactory->create()->setOrderItemId((int)$orderItem->getId())->setQty(0);
            }
        }
        return $items;
    }

    /**
     * Magento takes the adjustment in the shop's base currency
     *
     * The converted rest can be a cent more than what is left there, which
     * Magento refuses.
     *
     * @param Order $order
     * @param float $amount
     * @return float
     */
    private function toBaseCurrency(Order $order, float $amount): float
    {
        return min(
            round($amount / ((float)$order->getBaseToOrderRate() ?: 1.0), 2),
            $this->baseLeft($order)
        );
    }

    /**
     * What is left to refund in the shop's base currency
     *
     * @param Order $order
     * @return float
     */
    private function baseLeft(Order $order): float
    {
        return round((float)$order->getBaseTotalPaid() - (float)$order->getBaseTotalRefunded(), 2);
    }

    /**
     * A number above zero, written as 12, 12.5 or 12,50
     *
     * @param array<string, mixed> $config
     * @param string $key
     * @return float|null
     */
    private function number(array $config, string $key): ?float
    {
        $value = $this->stringConfig($config, $key, '');
        if (!preg_match('/^\d+(?:\.\d+|,\d{1,2})?$/', $value)) {
            return null;
        }
        $number = (float)str_replace(',', '.', $value);
        return $number > 0 ? $number : null;
    }
}
