<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\Exception\MailException;
use Magento\Framework\Phrase;
use Magento\Payment\Helper\Data as PaymentHelper;
use Magento\Store\Model\App\Emulation;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Email\TemplateRenderer;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\SendPaymentReminder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeTransportBuilder;
use PHPUnit\Framework\TestCase;

class SendPaymentReminderTest extends TestCase
{
    private FakeTransportBuilder $mailer;

    public function setUp(): void
    {
        $this->mailer = new FakeTransportBuilder();
    }

    public function testRemindsTheCustomerOnce(): void
    {
        $order = new FakeOrder(['total_due' => 66.0, 'customer_is_guest' => 1]);
        $action = $this->action($order);

        $first = $action->execute($this->ctx(), ['message' => 'Please pay']);
        $second = $action->execute($this->ctx(), ['message' => 'Please pay']);

        $this->assertSame(['to' => 'jane@example.com', 'amount_due' => 66.0], $first->getOutput());
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $second->getStatus());
        $this->assertCount(1, $this->mailer->sent);
        $mail = $this->mailer->sent[0];
        $this->assertSame('mageos_workflows_payment_reminder', $mail['template']);
        $this->assertSame('sales', $mail['from']);
        $this->assertSame('Please pay', $mail['vars']['message']);
        $this->assertSame('$66.00', $mail['vars']['reminder']['amount_due']);
        $this->assertSame('Jane Guest', $mail['vars']['reminder']['customer_name']);
        $this->assertStringContainsString('jane@example.com', $order->comments[0]);
    }

    public function testDateAndAmountAreWrittenAsInTheOrdersStore(): void
    {
        $emulation = $this->emulation();
        $order = new class ($emulation) extends FakeOrder {
            public function __construct(private readonly object $emulation)
            {
                parent::__construct(['total_due' => 66.0, 'created_at' => '2026-12-24 23:30:00']);
            }

            public function formatPriceTxt($price)
            {
                return $price . ' in store ' . $this->emulation->store;
            }
        };

        $this->action($order, $emulation, 'de_DE', 'Europe/Berlin')->execute($this->ctx(), []);

        $reminder = $this->mailer->sent[0]['vars']['reminder'];
        $this->assertSame('66 in store 1', $reminder['amount_due']);
        $this->assertSame('25.12.2026', $reminder['created_at']);
        $this->assertNull($emulation->store);
    }

    public function testNobodyIsRemindedWithoutAReason(): void
    {
        $orders = [
            'paid' => ['total_due' => 0.0],
            'canceled' => ['total_due' => 66.0, 'state' => 'canceled'],
            'closed' => ['total_due' => 66.0, 'state' => 'closed'],
            'payment review' => ['total_due' => 66.0, 'state' => 'payment_review'],
            'card authorized' => ['total_due' => 66.0, 'payment' => ['amount_authorized' => '66.0000']],
        ];
        foreach ($orders as $case => $values) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action(new FakeOrder($values))->$method($this->ctx(), []);
                $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus(), $case);
            }
        }
        $this->assertSame([], $this->mailer->sent);
    }

    public function testAnOrderOnHoldGetsNoReminder(): void
    {
        $result = $this->action(new FakeOrder(['total_due' => 66.0, 'state' => 'holded']))->execute($this->ctx(), []);

        $this->assertStringContainsString('is on hold', (string)$result->getError());
        $this->assertSame([], $this->mailer->sent);
    }

    public function testAMailServerProblemIsRetried(): void
    {
        $action = $this->action(new FakeOrder(['total_due' => 66.0]));
        $this->mailer->throwOnSend = new MailException(new Phrase('No connection'));

        $this->assertTrue($action->execute($this->ctx(), [])->isRetryable());

        $this->mailer->throwOnSend = null;
        $this->assertTrue($action->execute($this->ctx(), [])->isSuccess());
        $this->assertCount(1, $this->mailer->sent);
    }

    public function testThePreviewSendsNothing(): void
    {
        $order = new FakeOrder(['total_due' => 66.0]);
        $preview = $this->action($order)->previewEmail($this->ctx(), ['message' => 'Please pay']);

        $this->assertSame([
            'to' => $order->getCustomerEmail(),
            'subject' => 'mageos_workflows_payment_reminder',
            'html' => 'Please pay|' . $order->getIncrementId(),
        ], $preview);
        $this->assertSame([], $this->mailer->sent);
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42));
    }

    private function emulation(): Emulation
    {
        return new class extends Emulation {
            public ?int $store = null;

            public function __construct()
            {
            }

            public function startEnvironmentEmulation($storeId, $area = 'frontend', $force = false)
            {
                $this->store = $storeId;
            }

            public function stopEnvironmentEmulation()
            {
                $this->store = null;
                return $this;
            }
        };
    }

    private function action(
        FakeOrder $order,
        ?Emulation $emulation = null,
        string $locale = 'en_US',
        string $timezone = 'UTC'
    ): SendPaymentReminder {
        return new SendPaymentReminder(
            new FakeOrderRepository($order),
            $this->mailer,
            new class extends PaymentHelper {
                public function __construct()
                {
                }

                public function getInfoBlockHtml($info, $storeId)
                {
                    return 'Bank transfer';
                }
            },
            new StubScopeConfig([
                'sales_email/order/identity' => 'sales',
                'general/locale/code' => $locale,
                'general/locale/timezone' => $timezone,
            ]),
            new FakeOnceGuard(),
            $emulation ?? $this->emulation(),
            new class extends TemplateRenderer {
                public function __construct()
                {
                }

                public function render(string $templateId, array $vars, int $storeId): array
                {
                    return ['subject' => $templateId, 'html' => $vars['message'] . '|' . $vars['reminder']['increment_id']];
                }
            }
        );
    }
}
