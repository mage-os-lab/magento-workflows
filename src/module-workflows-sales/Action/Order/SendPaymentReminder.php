<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\PreviewsEmailInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\Workflows\Model\Email\TemplateRenderer;

/**
 * order.send_payment_reminder: emails the customer about an unpaid order. Paid
 * and stopped orders are skipped, so it can run on a schedule for all orders.
 *
 * An email can't be taken back: a redelivered step doesn't send it again.
 */
class SendPaymentReminder extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface,
    PreviewsEmailInterface,
    SummarizesResultInterface
{
    private const TEMPLATE = 'mageos_workflows_payment_reminder';

    private const STOPPED_STATES = [
        Order::STATE_CANCELED,
        Order::STATE_CLOSED,
        Order::STATE_PAYMENT_REVIEW,
    ];

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param TransportBuilder $transportBuilder
     * @param PaymentHelper $paymentHelper
     * @param ScopeConfigInterface $scopeConfig
     * @param OnceGuard $onceGuard
     * @param Emulation $emulation
     * @param TemplateRenderer $templateRenderer
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly TransportBuilder $transportBuilder,
        private readonly PaymentHelper $paymentHelper,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly OnceGuard $onceGuard,
        private readonly Emulation $emulation,
        private readonly TemplateRenderer $templateRenderer
    ) {
        parent::__construct($orderRepository);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.send_payment_reminder';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Send Payment Reminder');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Emails the customer the open amount and how to pay it. Paid orders are skipped.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'message',
                'label' => (string)__('Message'),
                'type' => 'textarea',
                'required' => false,
                'placeholder' => (string)__(
                    'We haven\'t received your payment for this order yet. '
                    . 'If you have already paid, please ignore this email.'
                ),
                'help' => (string)__('Replaces the text above. The amount, payment details and items follow below it.'),
            ],
            [
                'name' => 'template_id',
                'label' => (string)__('Email template'),
                'type' => 'select',
                'required' => false,
                'placeholder' => (string)__('Payment Reminder'),
                'help' => (string)__(
                    'To use your own, create one from "Payment Reminder" under Marketing > Email Templates.'
                ),
                'options_search' => ['source' => 'email_templates', 'min_chars' => 0],
            ],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['message' => self::MESSAGE];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'to' => (string)__('Email address'),
            'amount_due' => (string)__('Open amount'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        return empty($output['to']) ? '' : (string)__('Payment reminder to %1', $output['to']);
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

        if (!$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
            return ActionResult::skipped((string)__(
                'This step was interrupted earlier. The reminder may already be out, so it isn\'t sent again.'
            ));
        }

        $to = (string)$order->getCustomerEmail();
        try {
            $this->send($order, $to, $config);
        } catch (MailException $e) {
            // Nothing was sent, so the next try may send it
            $this->onceGuard->release($ctx, $this->stepKey($ctx));
            return ActionResult::failure((string)__('Couldn\'t send the reminder: %1', $this->reason($e)), true);
        } catch (\Exception $e) {
            return ActionResult::failure((string)__('Couldn\'t send the reminder: %1', $this->reason($e)));
        }

        try {
            $order->addCommentToStatusHistory(
                (string)__('Payment reminder sent to %1 by the workflow "%2".', $to, $this->workflowName($ctx))
            )->setIsCustomerNotified(1);
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            return ActionResult::failure((string)__(
                'The reminder was sent, but the comment on order %1 couldn\'t be saved: %2',
                $order->getIncrementId(),
                $this->reason($e)
            ));
        }
        return ActionResult::success(['to' => $to, 'amount_due' => (float)$order->getTotalDue()]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $order = $this->loadOrder($ctx);
        $this->rememberNoChange($ctx);
        return $this->check($order) ?? $this->simulated((string)__(
            'Remind %1 to pay %2 for order %3',
            $order->getCustomerEmail(),
            $order->formatPriceTxt($order->getTotalDue()),
            $order->getIncrementId()
        ), ['to' => (string)$order->getCustomerEmail(), 'amount_due' => (float)$order->getTotalDue()]);
    }

    /**
     * @inheritDoc
     */
    public function previewEmail(ExecutionContextInterface $ctx, array $config): array
    {
        $order = $this->loadOrder($ctx);
        return ['to' => (string)$order->getCustomerEmail()] + $this->templateRenderer->render(
            (string)$this->stringConfig($config, 'template_id', self::TEMPLATE),
            $this->getTemplateVars($order, $config),
            (int)$order->getStoreId()
        );
    }

    /**
     * Why the customer must not be reminded, or null
     *
     * @param Order $order
     * @return ActionResult|null
     */
    private function check(Order $order): ?ActionResult
    {
        if ($order->getState() === Order::STATE_HOLDED) {
            return ActionResult::failure((string)$this->getObstacle($order));
        }
        if (in_array($order->getState(), self::STOPPED_STATES, true)) {
            return ActionResult::skipped((string)__(
                'No reminder for order %1 (status: %2)',
                $order->getIncrementId(),
                $order->getStatusLabel()
            ));
        }
        if ($order->getTotalDue() <= 0) {
            return ActionResult::skipped((string)__('Order %1 is already paid', $order->getIncrementId()));
        }
        if ((float)$order->getPayment()->getAmountAuthorized() > 0) {
            return ActionResult::skipped((string)__(
                'The customer has already authorized the payment for order %1. Create an invoice to collect it.',
                $order->getIncrementId()
            ));
        }
        if (!$order->getCustomerEmail()) {
            return ActionResult::failure((string)__('Order %1 has no email address', $order->getIncrementId()));
        }
        return null;
    }

    /**
     * Send the email in the language and design of the order's store
     *
     * @param Order $order
     * @param string $to
     * @param array<string, mixed> $config
     * @return void
     */
    private function send(Order $order, string $to, array $config): void
    {
        $storeId = (int)$order->getStoreId();
        $vars = $this->getTemplateVars($order, $config);

        $this->transportBuilder
            ->setTemplateIdentifier($this->stringConfig($config, 'template_id', self::TEMPLATE))
            ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
            ->setTemplateVars($vars)
            ->setFromByScope(
                (string)$this->scopeConfig->getValue(
                    'sales_email/order/identity',
                    ScopeInterface::SCOPE_STORE,
                    $storeId
                ),
                $storeId
            )
            ->addTo($to, $vars['reminder']['customer_name'])
            ->getTransport()
            ->sendMessage();
    }

    /**
     * @param Order $order
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function getTemplateVars(Order $order, array $config): array
    {
        $address = $order->getBillingAddress();
        /** @var Payment $payment */
        $payment = $order->getPayment();

        return [
            'order' => $order,
            'order_id' => (int)$order->getEntityId(),
            'store' => $order->getStore(),
            'message' => $this->stringConfig($config, 'message', ''),
            'payment_html' => $this->paymentHelper->getInfoBlockHtml($payment, (int)$order->getStoreId()),
            'reminder' => [
                'increment_id' => $order->getIncrementId(),
                'customer_name' => $order->getCustomerIsGuest() && $address !== null
                    ? $address->getFirstname() . ' ' . $address->getLastname()
                    : $order->getCustomerName(),
            ] + $this->formatted($order),
        ];
    }

    /**
     * Date and amount as people in the order's store write them
     *
     * @param Order $order
     * @return array<string, string>
     */
    private function formatted(Order $order): array
    {
        $storeId = (int)$order->getStoreId();
        // Not getCreatedAtFormatted(): it keeps the language of the first store a consumer worked for
        $date = new \IntlDateFormatter(
            (string)$this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::NONE,
            (string)$this->scopeConfig->getValue('general/locale/timezone', ScopeInterface::SCOPE_STORE, $storeId)
        );
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            $amount = (string)$order->formatPriceTxt($order->getTotalDue());
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
        return [
            'created_at' => (string)$date->format(new \DateTime($order->getCreatedAt() . ' UTC')),
            'amount_due' => $amount,
        ];
    }
}
