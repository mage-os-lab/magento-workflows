<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Payment;
use Magento\Sales\Model\Service\InvoiceService;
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
 * order.create_invoice: invoices everything that isn't invoiced yet.
 * canInvoice() makes a second run skip.
 *
 * Collecting money through the payment provider is never retried: without a
 * clear answer the customer may already have been charged.
 */
class CreateInvoice extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    SummarizesResultInterface
{
    private const CAPTURE_ONLINE = 'online';
    private const CAPTURE_OFFLINE = 'offline';

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param InvoiceService $invoiceService
     * @param TransactionFactory $transactionFactory
     * @param OrderMailer $mailer
     * @param OnceGuard $onceGuard
     * @param OrderLock $orderLock
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly InvoiceService $invoiceService,
        private readonly TransactionFactory $transactionFactory,
        private readonly OrderMailer $mailer,
        private readonly OnceGuard $onceGuard,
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
        return 'order.create_invoice';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Create Invoice');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Invoices everything on the order that hasn\'t been invoiced yet and records the payment.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'capture',
                'label' => (string)__('Payment'),
                'type' => 'select',
                'required' => true,
                'default' => self::CAPTURE_OFFLINE,
                'options' => [
                    ['value' => self::CAPTURE_OFFLINE, 'label' => (string)__('Mark as paid')],
                    ['value' => self::CAPTURE_ONLINE,
                        'label' => (string)__('Collect the money through the payment provider')],
                ],
                'help' => (string)__(
                    'Collecting works for payments the customer has authorized, such as by card. '
                    . 'Orders paid without a provider, for example by bank transfer, are marked as paid.'
                ),
            ],
            [
                'name' => 'notify',
                'label' => (string)__('Send the invoice email to the customer'),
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
            'invoice_increment_id' => (string)__('Invoice number'),
            'grand_total' => (string)__('Invoice total'),
            'invoice_id' => (string)__('Invoice ID'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        $number = (string)($output['invoice_increment_id'] ?? '');

        return (string)($number === '' ? __('Invoice created') : __('Invoice %1 created', $number));
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->orderLock->with($this->loadOrder($ctx), fn () => $this->createInvoice($ctx, $config));
    }

    /**
     * Invoice what is left of the order
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return ActionResultInterface
     */
    private function createInvoice(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $capture = $this->stringConfig($config, 'capture', self::CAPTURE_OFFLINE);
        if (!in_array($capture, [self::CAPTURE_ONLINE, self::CAPTURE_OFFLINE], true)) {
            return ActionResult::failure((string)__('Choose how to record the payment in this step'));
        }
        $order = $this->loadOrder($ctx);
        if (!$order->canInvoice()) {
            return $this->nothingToInvoice($order);
        }
        $online = false;
        $collected = false;
        try {
            $online = $this->asksProvider($order, $capture);
            if ($online === null) {
                return $this->notCollectable($order);
            }
            $invoice = $this->invoiceService->prepareInvoice($order);
            if (!$invoice->getTotalQty()) {
                return $this->nothingToInvoice($order);
            }
            if ($online && !$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
                return $this->unclear($order);
            }
            $invoice->setData('requested_capture_case', $online ? Invoice::CAPTURE_ONLINE : Invoice::CAPTURE_OFFLINE);
            $invoice->register();
            $collected = $online;
            $invoice->getOrder()->setData('is_in_process', true);

            $this->transactionFactory->create()
                ->addObject($invoice)
                ->addObject($invoice->getOrder())
                ->save();
        } catch (\Exception $e) {
            return $this->failed($ctx, $order, $e, $online, $collected);
        }

        $output = [
            'invoice_id' => (int)$invoice->getEntityId(),
            'invoice_increment_id' => (string)$invoice->getIncrementId(),
            'grand_total' => (float)$invoice->getGrandTotal(),
            'capture' => $online ? self::CAPTURE_ONLINE : self::CAPTURE_OFFLINE,
        ];
        if ($online && (int)$invoice->getState() !== Invoice::STATE_PAID) {
            $output['notice'] = (string)__('The payment provider hasn\'t confirmed the payment yet');
        }
        if ($this->boolConfig($config, 'notify')) {
            $output['notified'] = $this->mailer->sendDocument($invoice);
            if (!$output['notified']) {
                return ActionResult::failure(
                    (string)__('The invoice was created, but the email couldn\'t be sent.'),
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
        $order = $this->loadOrder($ctx);
        if (!$order->canInvoice()) {
            return $this->nothingToInvoice($order);
        }
        $online = $this->asksProvider($order, $this->stringConfig($config, 'capture', self::CAPTURE_OFFLINE));
        if ($online === null) {
            return $this->notCollectable($order);
        }
        $this->rememberDocument($ctx, $order, 'invoice');

        return $this->simulated($online
            ? (string)__('Invoice order %1 and collect the payment', $order->getIncrementId())
            : (string)__('Invoice order %1 and mark it as paid', $order->getIncrementId()));
    }

    /**
     * What went wrong, and whether money may have moved
     *
     * @param ExecutionContextInterface $ctx
     * @param Order $order
     * @param \Exception $e
     * @param bool $online
     * @param bool $collected the payment provider said yes, but the invoice isn't stored
     * @return ActionResult
     */
    private function failed(
        ExecutionContextInterface $ctx,
        Order $order,
        \Exception $e,
        bool $online,
        bool $collected
    ): ActionResult {
        if ($collected) {
            return ActionResult::failure((string)__(
                'The payment for order %1 was collected, but the invoice couldn\'t be saved: %2 '
                . 'Don\'t collect it again. Create the invoice by hand and mark it as paid.',
                $order->getIncrementId(),
                $this->reason($e)
            ));
        }
        if ($online && !$e instanceof LocalizedException) {
            return $this->unclear($order);
        }
        if ($online) {
            // Declined, or the order's data doesn't allow it: a clear answer
            $this->onceGuard->release($ctx, $this->stepKey($ctx));
        }
        return ActionResult::failure(
            (string)__('Couldn\'t invoice order %1: %2', $order->getIncrementId(), $this->reason($e)),
            !$e instanceof LocalizedException
        );
    }

    /**
     * Whether to collect the money through the payment provider
     *
     * @param Order $order
     * @param string $capture
     * @return bool|null null when the provider can't, because the authorization is used up or
     *                   canceled. Magento would create an unpaid invoice then.
     */
    private function asksProvider(Order $order, string $capture): ?bool
    {
        if ($capture !== self::CAPTURE_ONLINE) {
            return false;
        }
        /** @var Payment $payment */
        $payment = $order->getPayment();
        if ($payment->canCapture()) {
            return true;
        }
        return $payment->getMethodInstance()->isGateway() ? null : false;
    }

    /**
     * Say why no invoice was created
     *
     * @param Order $order
     * @return ActionResult
     */
    private function notCollectable(Order $order): ActionResult
    {
        return ActionResult::failure((string)__(
            'The payment for order %1 can\'t be collected through the payment provider. '
            . 'The authorization may have expired or been canceled.',
            $order->getIncrementId()
        ));
    }

    /**
     * Everything is invoiced, or the order's state doesn't allow it
     *
     * @param Order $order
     * @return ActionResult
     */
    private function nothingToInvoice(Order $order): ActionResult
    {
        $obstacle = $this->getObstacle($order);

        return $obstacle !== null
            ? ActionResult::failure($obstacle)
            : ActionResult::skipped((string)__('Order %1 is already invoiced', $order->getIncrementId()));
    }

    /**
     * The payment provider was asked, but we don't know how it ended
     *
     * @param Order $order
     * @return ActionResult
     */
    private function unclear(Order $order): ActionResult
    {
        return ActionResult::failure((string)__(
            'The payment provider didn\'t give a clear answer, so order %1 may already be paid. '
            . 'Check there before you try again.',
            $order->getIncrementId()
        ));
    }
}
