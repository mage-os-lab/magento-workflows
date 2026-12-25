<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Magento\Sales\Api\CreditmemoRepositoryInterface;
use Magento\Sales\Api\Data\CreditmemoCreationArgumentsInterfaceFactory;
use Magento\Sales\Api\Data\CreditmemoItemCreationInterfaceFactory;
use Magento\Sales\Api\RefundOrderInterface;
use Magento\Sales\Model\Order\CreditmemoDocumentFactory;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\CreateCreditmemo;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderLock;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderMailer;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

class CreateCreditmemoTest extends TestCase
{
    private FakeOrder $order;
    private object $refunds;
    private FakeOrderMailer $mailer;
    private FakeOrderLock $orderLock;

    public function setUp(): void
    {
        $this->order = new FakeOrder(['total_paid' => 115.0]);
        $this->mailer = new FakeOrderMailer();
        $this->orderLock = new FakeOrderLock();
        $this->order->items = [$this->item(1, false), $this->item(2, true)];
        $this->refunds = new class implements RefundOrderInterface {
            public array $calls = [];
            public ?\Throwable $throw = null;

            public function execute(
                $orderId,
                array $items = [],
                $notify = false,
                $appendComment = false,
                $comment = null,
                $arguments = null
            ): int {
                $this->calls[] = [
                    'items' => array_map(fn ($item) => $item->getData(), $items),
                    'notify' => $notify,
                    'arguments' => $arguments?->getData(),
                ];
                if ($this->throw !== null) {
                    throw $this->throw;
                }
                return 500;
            }
        };
    }

    public function testRefundsEverythingOnce(): void
    {
        $action = $this->action();

        $first = $action->execute($this->ctx(), ['notify' => '1']);
        $again = $action->execute($this->ctx(), ['notify' => '1']);

        $this->assertSame([
            'creditmemo_id' => 500,
            'creditmemo_increment_id' => 'CM-500',
            'refund_amount' => 12.5,
            'notified' => true,
        ], $first->getOutput());
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $again->getStatus());
        $this->assertSame(
            [['items' => [], 'notify' => false, 'arguments' => ['adjustment_negative' => 0.0]]],
            $this->refunds->calls
        );
        $this->assertCount(1, $this->mailer->sent, 'the email goes out when the refund is stored');
        $this->assertSame(2, $this->orderLock->uses);
    }

    /**
     * After an amount was refunded, all items together cost more than what is left.
     */
    public function testTheRestIsRefundedAfterAnEarlierAmount(): void
    {
        $this->order->values['total_refunded'] = 15.0;

        $this->assertTrue($this->action()->execute($this->ctx(), [])->isSuccess());

        $this->assertSame(['adjustment_negative' => 15.0], $this->refunds->calls[0]['arguments']);
    }

    public function testAnEmailProblemDoesNotUndoTheRefund(): void
    {
        $this->mailer->works = false;

        $result = $this->action()->execute($this->ctx(), ['notify' => '1']);

        $this->assertTrue($result->isFailure(), 'The next step may tell the customer about it');
        $this->assertFalse($result->isRetryable());
        $this->assertFalse($result->getOutput()['notified']);
        $this->assertSame(1, count($this->refunds->calls));
    }

    /**
     * An empty item list would refund all items on top of the amount.
     */
    public function testAnAmountIsRefundedWithoutItemsAndShipping(): void
    {
        $this->action()->execute($this->ctx(), ['mode' => 'fixed', 'amount' => '15,50']);

        $this->assertSame([['order_item_id' => 1, 'qty' => 0]], $this->refunds->calls[0]['items']);
        $this->assertSame(
            ['shipping_amount' => 0, 'adjustment_positive' => 15.5],
            $this->refunds->calls[0]['arguments']
        );
    }

    public function testAmounts(): void
    {
        $cases = [
            'percentage of what was paid' => [['mode' => 'percent', 'percent' => '12.5'], [], 14.38],
            'fixed' => [['mode' => 'fixed', 'amount' => '20.0000'], [], 20.0],
            'never more than what is left' => [['mode' => 'fixed', 'amount' => '50'], ['total_refunded' => 100.0], 15.0],
            'in the base currency' => [
                ['mode' => 'fixed', 'amount' => '10'],
                ['base_to_order_rate' => 0.8, 'base_total_paid' => 143.75],
                12.5,
            ],
            'the converted rest is a cent more than what is left' => [
                ['mode' => 'fixed', 'amount' => '999'],
                [
                    'base_to_order_rate' => 0.7531, 'total_paid' => 29.38, 'total_refunded' => 11.34,
                    'base_total_paid' => 39.0, 'base_total_refunded' => 15.06,
                ],
                23.94,
            ],
        ];
        foreach ($cases as $case => [$config, $values, $expected]) {
            $this->setUp();
            $this->order->values = $values + $this->order->values;
            $this->assertTrue($this->action()->execute($this->ctx(), $config)->isSuccess(), $case);
            $this->assertSame($expected, $this->refunds->calls[0]['arguments']['adjustment_positive'], $case);
        }
    }

    public function testWrongNumbersFailBeforeAnythingIsRefunded(): void
    {
        $configs = [
            ['mode' => 'percent'],
            ['mode' => 'percent', 'percent' => '101'],
            ['mode' => 'percent', 'percent' => '0'],
            ['mode' => 'percent', 'percent' => 'ten'],
            ['mode' => 'fixed'],
            ['mode' => 'fixed', 'amount' => '-5'],
            ['mode' => 'fixed', 'amount' => '1,234.50'],
            ['mode' => 'nope'],
        ];
        foreach ($configs as $config) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action()->$method($this->ctx(), $config);
                $this->assertTrue($result->isFailure(), (string)json_encode($config));
                $this->assertFalse($result->isRetryable());
            }
        }
        $this->assertSame([], $this->refunds->calls);
    }

    public function testNothingToRefundIsSkipped(): void
    {
        foreach ([['can_creditmemo' => false], ['total_paid' => null], ['total_refunded' => 115.0]] as $values) {
            $this->setUp();
            $this->order->values = $values + $this->order->values;
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action()->$method($this->ctx(), ['mode' => 'percent', 'percent' => '10']);
                $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
            }
        }
    }

    public function testOnlyTechnicalProblemsAreRetried(): void
    {
        $action = $this->action();
        $this->refunds->throw = new \RuntimeException('Lock wait timeout');
        $this->assertTrue($action->execute($this->ctx(), [])->isRetryable());

        $this->refunds->throw = new LocalizedException(new Phrase("Creditmemo Document Validation Error(s):\nNo"));
        $result = $action->execute($this->ctx(), []);
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString(': No.', (string)$result->getError());
    }

    public function testSimulatingNamesTheAmount(): void
    {
        $result = $this->action()->simulate($this->ctx(), ['mode' => 'percent', 'percent' => '10']);

        $this->assertStringContainsString('EUR 11.50', $result->getOutput()['would']);
        $this->assertSame([], $this->refunds->calls);
    }

    private function ctx(array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), $trigger);
    }

    private function item(int $id, bool $dummy): object
    {
        return new class ($id, $dummy) {
            public function __construct(private readonly int $id, private readonly bool $dummy)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function isDummy(): bool
            {
                return $this->dummy;
            }
        };
    }

    private function action(): CreateCreditmemo
    {
        $argumentsFactory = new class extends CreditmemoCreationArgumentsInterfaceFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                return new DataObject();
            }
        };
        $itemFactory = new class extends CreditmemoItemCreationInterfaceFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                return new DataObject();
            }
        };
        $creditmemos = new class implements CreditmemoRepositoryInterface {
            public function get($id)
            {
                return new DataObject(['increment_id' => 'CM-' . $id, 'grand_total' => '12.5000']);
            }

            public function getList($searchCriteria)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function create()
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function delete($entity)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function save($entity)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        return new CreateCreditmemo(
            new FakeOrderRepository($this->order),
            $this->refunds,
            $creditmemos,
            $argumentsFactory,
            $itemFactory,
            new class extends CreditmemoDocumentFactory {
                public function __construct()
                {
                }

                public function createFromOrder(
                    $order,
                    array $items = [],
                    $comment = null,
                    $appendComment = false,
                    $arguments = null
                ) {
                    // All items and shipping
                    return new DataObject(['base_grand_total' => 115.0]);
                }
            },
            new FakeOnceGuard(),
            $this->mailer,
            $this->orderLock
        );
    }
}
