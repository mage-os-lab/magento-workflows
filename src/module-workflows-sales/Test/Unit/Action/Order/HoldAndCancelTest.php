<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use MageOS\Workflows\Model\DryRun\SimulatedChanges;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\Cancel;
use MageOS\WorkflowsSales\Action\Order\FlagFraud;
use MageOS\WorkflowsSales\Action\Order\Hold;
use MageOS\WorkflowsSales\Action\Order\Unhold;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

class HoldAndCancelTest extends TestCase
{
    public function testCancelingAnOrderOnHoldReleasesItFirst(): void
    {
        $order = (new FakeOrder())->hold();
        $repository = new FakeOrderRepository($order);

        $result = (new Cancel($repository))->execute($this->ctx(), ['reason' => 'Rejected']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('canceled', $order->getState());
        $this->assertSame(['Canceled by the workflow "Check". Rejected'], $order->comments);
        $this->assertSame(1, $repository->saves);
    }

    public function testOnlyWhatIsAlreadySoIsNothingToDo(): void
    {
        $cases = [
            [Cancel::class, ['state' => 'canceled'], 'Order 100000042 is already canceled'],
            [Hold::class, ['state' => 'holded'], 'Order 100000042 is already on hold'],
            [Unhold::class, [], 'Order 100000042 isn\'t on hold (status: Pending)'],
        ];
        foreach ($cases as [$action, $values, $reason]) {
            $repository = new FakeOrderRepository(new FakeOrder($values));
            foreach ([false, true] as $isTest) {
                $result = (new $action($repository))->{$isTest ? 'simulate' : 'execute'}($this->ctx($isTest), []);
                $this->assertSame($reason, $result->getOutput()['reason'] ?? null);
            }
            $this->assertSame(0, $repository->saves);
        }
    }

    public function testWhatCantBeDoneAnyMoreFails(): void
    {
        $order = ['state' => 'processing', 'status' => 'processing', 'total_paid' => 20.0];
        $cases = [
            [Cancel::class, $order, 'already paid (status: Processing). Refund it instead.'],
            [Cancel::class, ['total_refunded' => 20.0, 'state' => 'closed'] + $order, 'can\'t be canceled any more'],
            // Releasing it doesn't help, so it stays on hold
            [Cancel::class, ['state' => 'holded', 'hold_before_state' => 'processing',
                'hold_before_status' => 'processing'] + $order, 'already paid'],
            [Hold::class, ['state' => 'complete', 'status' => 'complete'], 'can\'t be put on hold any more'],
        ];
        foreach ($cases as [$action, $values, $error]) {
            $order = new FakeOrder($values);
            foreach ([false, true] as $isTest) {
                $result = (new $action(new FakeOrderRepository($order)))
                    ->{$isTest ? 'simulate' : 'execute'}($this->ctx($isTest), []);
                $this->assertStringContainsString($error, (string)$result->getError());
                $this->assertFalse($result->isRetryable());
            }
            $this->assertSame($values['state'], $order->getState());
        }
    }

    public function testTheStepsOfATestBuildOnEachOther(): void
    {
        $repository = new FakeOrderRepository(new FakeOrder());
        $changes = new SimulatedChanges();
        $ctx = $this->ctx(true);
        $simulate = function (string $action, string $key, array $before) use ($repository, $changes, $ctx): ?string {
            $changes->enter($ctx, $key, $before);
            $result = (new $action($repository, $changes))->simulate($ctx, []);
            return $result->getOutput()['would'] ?? $result->getOutput()['reason'] ?? $result->getError();
        };

        $simulate(Hold::class, 's1', []);
        $this->assertSame('Order 100000042 is already on hold', $simulate(Hold::class, 's2', ['s1']));
        $this->assertSame(
            'Release order 100000042 from hold and cancel it',
            $simulate(Cancel::class, 's3', ['s1', 's2'])
        );
        $this->assertStringContainsString('already canceled', $simulate(Cancel::class, 's4', ['s1', 's2', 's3']));
        $this->assertStringContainsString(
            'can\'t be stopped any more',
            $simulate(FlagFraud::class, 's5', ['s1', 's2', 's3', 's4'])
        );
        $this->assertSame('Cancel order 100000042', $simulate(Cancel::class, 's6', []), 'On another path');
        $this->assertSame('new', $repository->order->getState());
    }

    private function ctx(bool $isTest = false): ExecutionContext
    {
        $execution = new WorkflowExecutionStub('uuid', 42);
        $execution->setCurrentStep('s1');

        return new ExecutionContext($execution, [], [], ['name' => 'Check'], $isTest);
    }
}
