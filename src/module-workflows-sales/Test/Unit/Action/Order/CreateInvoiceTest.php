<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\DB\TransactionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Api\Data\InvoiceInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Service\InvoiceService;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\CreateInvoice;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeInvoice;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderLock;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderMailer;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

/**
 * The money rules: capture online only when asked to, and never ask the payment provider twice.
 */
class CreateInvoiceTest extends TestCase
{
    private FakeOrder $order;
    private FakeInvoice $invoice;
    private FakeOrderMailer $mailer;
    private object $transaction;
    private CreateInvoice $action;
    private FakeOrderLock $orderLock;

    public function setUp(): void
    {
        $this->order = new FakeOrder();
        $this->invoice = new FakeInvoice($this->order);
        $this->mailer = new FakeOrderMailer();
        $this->transaction = new class {
            public array $objects = [];
            public int $saves = 0;
            public ?\Throwable $throw = null;

            public function addObject($object)
            {
                $this->objects[] = $object;
                return $this;
            }

            public function save()
            {
                $this->saves++;
                if ($this->throw !== null) {
                    throw $this->throw;
                }
                return $this;
            }
        };
        $invoiceService = new class ($this->invoice) extends InvoiceService {
            public function __construct(private readonly FakeInvoice $invoice)
            {
            }

            public function prepareInvoice(Order $order, array $orderItemsQtyToInvoice = []): InvoiceInterface
            {
                return $this->invoice;
            }
        };
        $transactionFactory = new class ($this->transaction) extends TransactionFactory {
            public function __construct(private readonly object $transaction)
            {
            }

            public function create(array $data = [])
            {
                return $this->transaction;
            }
        };
        $this->action = new CreateInvoice(
            new FakeOrderRepository($this->order),
            $invoiceService,
            $transactionFactory,
            $this->mailer,
            new FakeOnceGuard(),
            $this->orderLock = new FakeOrderLock()
        );
    }

    public function testMarksTheOrderAsPaidByDefault(): void
    {
        $result = $this->action->execute($this->ctx(), []);

        $this->assertSame([
            'invoice_id' => 900,
            'invoice_increment_id' => 'INV-900',
            'grand_total' => 49.5,
            'capture' => 'offline',
        ], $result->getOutput());
        $this->assertSame('offline', $this->invoice->values['requested_capture_case']);
        $this->assertSame([$this->invoice, $this->order], $this->transaction->objects);
        $this->assertSame(1, $this->transaction->saves);
        $this->assertTrue($this->order->values['is_in_process']);
        $this->assertSame([], $this->mailer->sent);
        $this->assertSame(1, $this->orderLock->uses);
    }

    public function testCollectsThePaymentAndEmailsTheInvoiceWhenAsked(): void
    {
        $result = $this->action->execute($this->ctx(), ['capture' => 'online', 'notify' => '1']);

        $this->assertSame('online', $this->invoice->values['requested_capture_case']);
        $this->assertTrue($result->getOutput()['notified']);
        $this->assertSame([$this->invoice], $this->mailer->sent);
    }

    public function testNothingToInvoiceIsSkipped(): void
    {
        $this->invoice->qty = 0.0;
        $this->assertSame(
            ActionResultInterface::STATUS_SKIPPED,
            $this->action->execute($this->ctx(), [])->getStatus()
        );

        $this->order->values['can_invoice'] = false;
        foreach (['execute', 'simulate'] as $method) {
            $result = $this->action->$method($this->ctx(), []);
            $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        }
        $this->assertSame(0, $this->transaction->saves);
    }

    public function testThePaymentProviderIsNeverAskedAgainWithoutAClearAnswer(): void
    {
        $this->invoice->throwOnRegister = new \RuntimeException('Operation timed out');

        foreach ([1, 2] as $delivery) {
            $result = $this->action->execute($this->ctx(), ['capture' => 'online']);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString('may already be paid', (string)$result->getError());
        }
        $this->assertSame(1, $this->invoice->registerCalls);
    }

    public function testADeclinedPaymentIsFinalButPeopleCanRunItAgain(): void
    {
        $this->invoice->throwOnRegister = new LocalizedException(new Phrase('The card was declined'));
        $result = $this->action->execute($this->ctx(), ['capture' => 'online']);
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('The card was declined.', (string)$result->getError());

        $this->invoice->throwOnRegister = null;
        $this->assertTrue($this->action->execute($this->ctx(), ['capture' => 'online'])->isSuccess());
    }

    public function testMoneyThatWasCollectedIsNeverCollectedAgain(): void
    {
        $this->transaction->throw = new LocalizedException(new Phrase('The accounting module said no'));

        foreach (['was collected', 'may already be paid'] as $expected) {
            $result = $this->action->execute($this->ctx(), ['capture' => 'online']);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString($expected, (string)$result->getError());
        }
        $this->assertSame(1, $this->invoice->registerCalls);
    }

    /**
     * Magento would create an unpaid invoice, and the step would look like a success.
     */
    public function testWithoutAUsableAuthorizationNoInvoiceIsCreated(): void
    {
        $this->order->values['payment'] = ['can_capture' => false];

        foreach (['execute', 'simulate'] as $method) {
            $result = $this->action->$method($this->ctx(), ['capture' => 'online']);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
        }
        $this->assertSame(0, $this->invoice->registerCalls);
        $this->assertTrue($this->action->execute($this->ctx(), [])->isSuccess(), 'marking it as paid still works');
    }

    public function testPaymentsWithoutAProviderAreMarkedAsPaid(): void
    {
        $this->order->values['payment'] = ['can_capture' => false, 'is_gateway' => false];

        $result = $this->action->execute($this->ctx(), ['capture' => 'online']);

        $this->assertSame('offline', $result->getOutput()['capture']);
        $this->assertSame('offline', $this->invoice->values['requested_capture_case']);
    }

    public function testSaysWhenThePaymentIsNotConfirmedYet(): void
    {
        $this->invoice->state = FakeInvoice::STATE_OPEN;

        $result = $this->action->execute($this->ctx(), ['capture' => 'online']);

        $this->assertStringContainsString('hasn\'t confirmed', $result->getOutput()['notice']);
    }

    public function testADatabaseProblemIsRetriedWhenNoMoneyMoves(): void
    {
        $this->invoice->throwOnRegister = new \RuntimeException('Lock wait timeout');

        $this->assertTrue($this->action->execute($this->ctx(), [])->isRetryable());
    }

    public function testUnknownPaymentFailsAndSimulatingChangesNothing(): void
    {
        $this->assertTrue($this->action->execute($this->ctx(), ['capture' => 'sideways'])->isFailure());
        $this->assertTrue($this->action->simulate($this->ctx(), ['capture' => 'online'])->isSuccess());
        $this->assertSame(0, $this->invoice->registerCalls);
    }

    private function ctx(array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), $trigger);
    }
}
