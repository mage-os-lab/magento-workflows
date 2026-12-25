<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Sales\Model\Order\Config as OrderConfig;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\ClearFraud;
use MageOS\WorkflowsSales\Action\Order\FlagFraud;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

/**
 * order.flag_fraud and order.clear_fraud
 */
class FraudTest extends TestCase
{
    public function testFlaggingHoldsTheOrderAndClearingRestoresIt(): void
    {
        $order = new FakeOrder(['state' => 'processing', 'status' => 'picking']);
        $repository = new FakeOrderRepository($order);

        $result = (new FlagFraud($repository))->execute($this->ctx(), ['reason' => 'Two countries']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['holded', 'fraud'], [$order->getState(), $order->getStatus()]);
        $this->assertSame(
            ['Flagged as suspected fraud by the workflow "Check". Two countries'],
            $order->comments
        );

        $result = $this->clear($repository)->execute($this->ctx(), []);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['processing', 'picking'], [$order->getState(), $order->getStatus()]);
        $this->assertSame('picking', $result->getOutput()['status']);
        $this->assertSame(2, $repository->saves);
    }

    public function testRunningTwiceChangesNothing(): void
    {
        $repository = new FakeOrderRepository(new FakeOrder());
        $flag = new FlagFraud($repository);
        $clear = $this->clear($repository);

        $flag->execute($this->ctx(), []);
        $this->assertSkipped($flag->execute($this->ctx(), []));
        $clear->execute($this->ctx(), []);
        $this->assertSkipped($clear->execute($this->ctx(), []));

        $this->assertSame(2, $repository->saves);
    }

    public function testAnOrderAlreadyOnHoldKeepsWhatItGoesBackTo(): void
    {
        $order = (new FakeOrder(['state' => 'processing', 'status' => 'processing']))->hold();

        (new FlagFraud(new FakeOrderRepository($order)))->execute($this->ctx(), []);

        $this->assertSame('fraud', $order->getStatus());
        $this->assertSame('processing', $order->getData('hold_before_state'));
    }

    public function testPaymentReviewKeepsItsState(): void
    {
        $order = new FakeOrder(['state' => 'payment_review', 'status' => 'payment_review']);
        $repository = new FakeOrderRepository($order);

        (new FlagFraud($repository))->execute($this->ctx(), []);
        $this->assertSame(['payment_review', 'fraud'], [$order->getState(), $order->getStatus()]);

        $this->clear($repository)->execute($this->ctx(), []);
        $this->assertSame(['payment_review', 'default of payment_review'], [$order->getState(), $order->getStatus()]);
    }

    public function testFinishedOrdersCantBeStopped(): void
    {
        foreach (['complete', 'closed', 'canceled'] as $state) {
            $repository = new FakeOrderRepository(new FakeOrder(['state' => $state, 'status' => $state]));

            $this->assertTrue((new FlagFraud($repository))->execute($this->ctx(), [])->isFailure());
            $this->assertTrue((new FlagFraud($repository))->simulate($this->ctx(), [])->isFailure());
            $this->assertSame(0, $repository->saves);
        }
    }

    private function assertSkipped(ActionResultInterface $result): void
    {
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
    }

    private function clear(FakeOrderRepository $repository): ClearFraud
    {
        return new ClearFraud($repository, new class extends OrderConfig {
            public function __construct()
            {
            }

            public function getStateDefaultStatus($state): ?string
            {
                return 'default of ' . $state;
            }
        });
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), [], [], ['name' => 'Check']);
    }
}
