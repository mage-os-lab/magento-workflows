<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsLoyalty\Test\Unit\Action;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use MageOS\WorkflowsLoyalty\Action\ChangePoints;
use MageOS\WorkflowsLoyalty\Test\Unit\Stub\FakePoints;
use PHPUnit\Framework\TestCase;

class ChangePointsTest extends TestCase
{
    private FakePoints $points;
    private FakeOnceGuard $onceGuard;
    private FakeCustomerRepository $customers;

    public function setUp(): void
    {
        $this->points = new FakePoints(50);
        $this->onceGuard = new FakeOnceGuard();
        $this->customers = new FakeCustomerRepository(new \stdClass());
    }

    private function change(array $config, string $method = 'execute', ?ExecutionContext $ctx = null): ActionResultInterface
    {
        return (new ChangePoints(
            $this->points,
            $this->customers,
            new LoopItems(new StubScopeConfig()),
            $this->onceGuard
        ))->$method($ctx ?? $this->context('customer'), $config + ['mode' => 'add', 'comment' => 'Thank you']);
    }

    private function context(string $entityType, array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(
            new WorkflowExecutionStub('u', 7, 1),
            $trigger,
            [],
            ['id' => 1, 'name' => 'Birthday', 'entity_type' => $entityType]
        );
    }

    public function testAddsPointsOnce(): void
    {
        $this->assertSame(['points' => 100, 'balance' => 150], $this->change(['points' => '100'])->getOutput());
        $this->assertSame(
            [[7, 100, 'adjust', ['comment' => 'Thank you', 'admin_user' => 'Workflow "Birthday"']]],
            $this->points->entries
        );
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $this->change(['points' => '100'])->getStatus());
        $this->assertCount(1, $this->points->entries);
    }

    public function testNeverRemovesMoreThanThereIs(): void
    {
        foreach (['simulate', 'execute'] as $method) {
            $result = $this->change(['mode' => 'remove', 'points' => '51'], $method);
            $this->assertStringContainsString('has only 50 points', (string) $result->getError());
        }
        $this->onceGuard->claimed = [];
        $result = $this->change(['mode' => 'remove', 'points' => '50']);
        $this->assertSame(['points' => -50, 'balance' => 0], $result->getOutput());
    }

    public function testAnOrderNamesItsCustomer(): void
    {
        $guest = $this->change(['points' => '5'], 'execute', $this->context('sales_order', ['customer_id' => null]));
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $guest->getStatus());
        $this->change(['points' => '5'], 'execute', $this->context('sales_order', ['customer_id' => '9']));
        $this->assertSame(9, $this->points->entries[0][0]);
    }

    public function testRefusesWrongSettingsAndRetriesOtherProblems(): void
    {
        foreach (['', '0', '-5', '1.5', 'ten', '99999999999'] as $points) {
            $result = $this->change(['points' => $points]);
            $this->assertTrue($result->isFailure() && !$result->isRetryable(), $points);
        }
        foreach (['', 'subtract'] as $mode) {
            $this->assertTrue($this->change(['points' => '5', 'mode' => $mode])->isFailure(), $mode);
        }
        $this->assertSame([], $this->points->entries, 'Never guess whether to give or take points');
        $this->assertTrue($this->change(['points' => '5', 'comment' => ' '])->isFailure());
        $this->points->problem = new \RuntimeException('Deadlock');
        $this->assertTrue($this->change(['points' => '5'])->isRetryable());
    }

    public function testSaysThatTheCustomerIsGone(): void
    {
        $this->customers->customer = null;
        $this->expectException(MissingRecordException::class);
        $this->change(['points' => '5']);
    }

    public function testATestRunChangesNothing(): void
    {
        $output = $this->change(['points' => '100'], 'simulate')->getOutput();
        $this->assertSame('Add 100 points, the customer then has 150', $output['would']);
        $output = $this->change(['mode' => 'remove', 'points' => '1'], 'simulate')->getOutput();
        $this->assertSame('Remove 1 point, the customer then has 49', $output['would']);
        $this->assertSame([], $this->points->entries);
    }
}
