<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Order;

use Magento\Sales\Model\Order\Config;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Order\ChangeStatus;
use MageOS\WorkflowsSales\Model\Option\OrderStatusOptionSource;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrder;
use MageOS\WorkflowsSales\Test\Unit\Stub\FakeOrderRepository;
use PHPUnit\Framework\TestCase;

class ChangeStatusTest extends TestCase
{
    private FakeOrder $order;
    private FakeOrderRepository $repository;
    private ChangeStatus $action;

    public function setUp(): void
    {
        $this->order = new FakeOrder(['state' => 'processing', 'status' => 'processing']);
        $this->repository = new FakeOrderRepository($this->order);
        $config = new class extends Config {
            public function __construct()
            {
            }

            public function getStateStatuses($state, $addLabels = true)
            {
                return $state === 'processing' ? ['processing' => 'Processing', 'packing' => 'Packing'] : [];
            }

            public function getStatusLabel($code)
            {
                // Magento has no name for a status that was deleted
                return $code === 'packed' ? '' : ucfirst((string)$code);
            }
        };
        $source = new class extends OrderStatusOptionSource {
            public function __construct()
            {
            }

            public function fetch(?string $query = null): array
            {
                return [['value' => 'packing', 'label' => 'Packing']];
            }
        };
        $this->action = new ChangeStatus($this->repository, $config, $source);
    }

    public function testChangesTheStatusAndSaysWhichWorkflowDidIt(): void
    {
        $result = $this->action->execute($this->ctx(), ['status' => 'packing']);

        $this->assertSame(['previous_status' => 'processing', 'status' => 'packing'], $result->getOutput());
        $this->assertSame('packing', $this->order->getStatus());
        $this->assertSame('processing', $this->order->getState());
        $this->assertStringContainsString('Status changed by the workflow', $this->order->comments[0]);
        $this->assertSame(1, $this->repository->saves);
    }

    public function testTheSameStatusIsSkipped(): void
    {
        foreach (['execute', 'simulate'] as $method) {
            $result = $this->action->$method($this->ctx(), ['status' => 'processing']);
            $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        }
        $this->assertSame(0, $this->repository->saves);
    }

    public function testAStatusOfAnotherStateFailsAndNamesThePossibleOnes(): void
    {
        foreach (['execute', 'simulate'] as $method) {
            $result = $this->action->$method($this->ctx(), ['status' => 'complete']);
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
            $this->assertStringContainsString('Processing, Packing', (string)$result->getError());
        }
        $this->assertSame('processing', $this->order->getStatus());
    }

    public function testAStatusThatWasDeletedIsStillNamed(): void
    {
        $result = $this->action->execute($this->ctx(), ['status' => 'packed']);

        $this->assertStringContainsString('"packed"', (string)$result->getError());
        $this->assertSame('Status changed to "packed"', $this->action->summarizeResult(['status' => 'packed']));
    }

    public function testADatabaseProblemIsRetried(): void
    {
        $this->repository->throwOnSave = new \RuntimeException('Lock wait timeout');

        $this->assertTrue($this->action->execute($this->ctx(), ['status' => 'packing'])->isRetryable());
    }

    public function testMissingStatusFailsAndSimulatingChangesNothing(): void
    {
        $this->assertTrue($this->action->execute($this->ctx(), [])->isFailure());
        $this->assertTrue($this->action->simulate($this->ctx(), ['status' => 'packing'])->isSuccess());
        $this->assertSame('processing', $this->order->getStatus());
    }

    public function testOffersTheStatusesOfTheShop(): void
    {
        $this->assertSame([['value' => 'packing', 'label' => 'Packing']], $this->action->getConfigForm()[0]['options']);
    }

    private function ctx(array $trigger = []): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42), $trigger);
    }
}
