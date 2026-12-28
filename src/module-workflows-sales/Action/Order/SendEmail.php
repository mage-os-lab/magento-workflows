<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\WorkflowsSales\Model\OrderMailer;
use MageOS\Workflows\Model\DryRun\SimulatedChanges;

/**
 * order.send_email: sends one of Magento's order emails again, or for the first
 * time. An order without a matching invoice, shipment, credit memo or comment
 * is skipped. A redelivered step doesn't send the email twice.
 */
class SendEmail extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    SummarizesResultInterface
{
    private const TYPE_CONFIRMATION = 'order_confirmation';
    private const TYPE_COMMENT = 'comment';

    /** Email type => group under Stores > Configuration > Sales > Sales Emails */
    private const CONFIG_GROUPS = [
        self::TYPE_CONFIRMATION => 'order',
        self::TYPE_COMMENT => 'order_comment',
        'invoice' => 'invoice',
        'shipment' => 'shipment',
        'creditmemo' => 'creditmemo',
    ];

    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderMailer $mailer
     * @param OnceGuard $onceGuard
     * @param SimulatedChanges|null $simulatedChanges
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly OrderMailer $mailer,
        private readonly OnceGuard $onceGuard,
        ?SimulatedChanges $simulatedChanges = null
    ) {
        parent::__construct($orderRepository, $simulatedChanges);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.send_email';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Send Order Email');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__(
            'Sends the customer one of your shop\'s order emails, such as the confirmation or the invoice.'
        );
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        $options = [];
        foreach ($this->names() as $type => $name) {
            $options[] = ['value' => $type, 'label' => $name];
        }
        return [
            [
                'name' => 'email_type',
                'label' => (string)__('Email'),
                'type' => 'select',
                'required' => true,
                'default' => self::TYPE_CONFIRMATION,
                'options' => $options,
                'help' => (string)__(
                    'Uses the templates and copies from Stores > Configuration > Sales > Sales Emails.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['to' => (string)__('Email address')];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        $name = $this->names()[$output['email_type'] ?? ''] ?? null;

        return $name === null || empty($output['to']) ? '' : (string)__('Email to %1: %2', $output['to'], $name);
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
        [$order, $type, $content] = $prepared;

        if (!$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
            return ActionResult::skipped((string)__(
                'This step was interrupted earlier. The email may already be out, so it isn\'t sent again.'
            ));
        }
        try {
            $sent = match ($type) {
                self::TYPE_CONFIRMATION => $this->mailer->sendConfirmation($order),
                self::TYPE_COMMENT => $this->mailer->sendComment($order, $content),
                default => $this->mailer->sendDocument($content),
            };
        } catch (\Exception $e) {
            return ActionResult::failure((string)__('Couldn\'t send the email: %1', $this->reason($e)));
        }
        if (!$sent) {
            // Magento logs why; the mail server may work on the next try
            $this->onceGuard->release($ctx, $this->stepKey($ctx));
            return ActionResult::failure(
                (string)__('The email for order %1 couldn\'t be sent', $order->getIncrementId()),
                true
            );
        }
        return ActionResult::success(['email_type' => $type, 'to' => (string)$order->getCustomerEmail()]);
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
        [$order, $type] = $prepared;
        $this->rememberNoChange($ctx);
        return $this->simulated((string)__(
            'Send the email "%1" for order %2 to %3',
            $this->names()[$type],
            $order->getIncrementId(),
            $order->getCustomerEmail()
        ), ['email_type' => $type, 'to' => (string)$order->getCustomerEmail()]);
    }

    /**
     * What to send, or why there is nothing to send
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{Order, string, mixed}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $type = $this->stringConfig($config, 'email_type', self::TYPE_CONFIRMATION);
        if (!isset(self::CONFIG_GROUPS[$type])) {
            return ActionResult::failure((string)__('There\'s no order email called "%1"', $type));
        }
        $order = $this->loadOrder($ctx);
        if ($type === self::TYPE_CONFIRMATION && $order->getState() === Order::STATE_CANCELED) {
            return ActionResult::failure((string)__(
                'Order %1 is canceled, so it doesn\'t get a confirmation.',
                $order->getIncrementId()
            ));
        }
        $content = $this->content($ctx, $order, $type);
        if ($content === null && !$this->wouldHaveDocument($ctx, $order, $type)) {
            return ActionResult::skipped((string)__(
                'Order %1 has nothing to send for "%2"',
                $order->getIncrementId(),
                $this->names()[$type]
            ));
        }
        if (!$this->mailer->isEnabled(self::CONFIG_GROUPS[$type], (int)$order->getStoreId())) {
            return ActionResult::failure((string)__(
                'The email "%1" is switched off under Stores > Configuration > Sales > Sales Emails',
                $this->names()[$type]
            ));
        }
        return [$order, $type, $content];
    }

    /**
     * The order, document or comment the email is about; null when there is none
     *
     * @param ExecutionContextInterface $ctx
     * @param Order $order
     * @param string $type
     * @return mixed
     */
    private function content(ExecutionContextInterface $ctx, Order $order, string $type)
    {
        return match ($type) {
            self::TYPE_CONFIRMATION => $order,
            self::TYPE_COMMENT => $this->latestVisibleComment($order),
            'invoice' => $this->currentDocument($ctx, $type, $order->getInvoiceCollection()->getItems()),
            'shipment' => $this->currentDocument($ctx, $type, $order->getShipmentsCollection()->getItems()),
            default => $this->currentDocument($ctx, $type, $order->getCreditmemosCollection()->getItems()),
        };
    }

    /**
     * Email type => name
     *
     * @return array<string, string>
     */
    private function names(): array
    {
        return [
            self::TYPE_CONFIRMATION => (string)__('Order confirmation'),
            'invoice' => (string)__('Latest invoice'),
            'shipment' => (string)__('Latest shipment'),
            'creditmemo' => (string)__('Latest credit memo'),
            self::TYPE_COMMENT => (string)__('Latest comment the customer can see'),
        ];
    }

    /**
     * The latest comment customers can see, without the markers order.add_comment used to leave
     *
     * @param Order $order
     * @return string|null
     */
    private function latestVisibleComment(Order $order): ?string
    {
        $latestTs = null;
        $latest = null;
        foreach ($order->getStatusHistories() ?: [] as $history) {
            if (!$history->getIsVisibleOnFront()) {
                continue;
            }
            $comment = trim((string)preg_replace('/<!--.*?-->/s', '', (string)$history->getComment()));
            if ($comment === '') {
                continue;
            }
            $ts = (int)strtotime((string)$history->getCreatedAt() . ' UTC');
            if ($latestTs === null || $ts >= $latestTs) {
                $latestTs = $ts;
                $latest = $comment;
            }
        }
        return $latest;
    }
}
