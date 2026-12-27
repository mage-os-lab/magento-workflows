<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Queue;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Event\ManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Queue\RetryForDay;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\RecordingRunHistory;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RetryLaterTest extends TestCase
{
    private RecordingResourceConnection $resource;

    private RecordingRunHistory $history;

    /** @var Executor&object{failed: array<int, string>} */
    private object $executor;

    private WorkflowExecutionStub $execution;

    /** @var array<int, array{string, string, string}> name, step and error */
    private array $events = [];

    public function setUp(): void
    {
        $this->execution = new WorkflowExecutionStub('uuid', 9, 1);
        $this->execution->setExecutionId(7)->setWorkflowId(3)->setMode('live');
        $this->resource = new RecordingResourceConnection();
        $this->history = new RecordingRunHistory();
        $this->executor = new class () extends Executor {
            /** @var array<int, string> */
            public array $failed = [];

            public function __construct()
            {
            }

            public function fail(int $executionId, string $error): void
            {
                $this->failed[$executionId] = $error;
            }
        };
    }

    private function handle(array|false $step): void
    {
        $this->resource->answers = [$step];
        $mask = new SecretMask();
        $mask->remember('api', 's3cr3t-key');
        $repository = new class ($this->execution) implements WorkflowExecutionRepositoryInterface {
            public function __construct(private readonly WorkflowExecutionInterface $execution)
            {
            }

            public function save(WorkflowExecutionInterface $execution): WorkflowExecutionInterface
            {
                return $execution;
            }

            public function getById(int $executionId): WorkflowExecutionInterface
            {
                return $this->execution;
            }

            public function getByUuid(string $uuid): WorkflowExecutionInterface
            {
                return $this->execution;
            }

            public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface
            {
                throw new \LogicException('Not used');
            }
        };
        $events = new class ($this->events) implements ManagerInterface {
            public function __construct(private array &$events)
            {
            }

            public function dispatch($eventName, array $data = [])
            {
                $this->events[] = [$eventName, $data['step_key'], $data['error']];
            }
        };
        (new RetryLater(
            $this->resource,
            $this->executor,
            $mask,
            $this->history,
            $repository,
            $events,
            new NullLogger()
        ))->handle(7, new \RuntimeException('no answer for s3cr3t-key'));
    }

    public function testTheDayHasABoundedNumberOfAttemptsAndOneLastChanceBeforeExpiry(): void
    {
        $day = new RetryForDay('Service unavailable', 86400);
        $now = 0;
        foreach ([5, 30, ...array_fill(0, 11, 120), 80] as $attempt => $minutes) {
            $due = $day->nextAttempt($attempt, $now);
            self::assertSame($now + $minutes * 60, $due);
            $now = $due;
        }
        self::assertSame(86100, $now);
        self::assertNull($day->nextAttempt(14, 1000));
        self::assertNull($day->nextAttempt(3, 86100));
        self::assertNull($day->nextAttempt(1, 90000));
    }

    public function testTheRunWaitsAndTheStepIsTriedAgain(): void
    {
        $this->handle(['step_execution_id' => '3', 'step_key' => 's2', 'attempts' => '1', 'error' => 'HTTP 503']);

        [[, $run], [, $step, $where]] = $this->resource->updates;
        $this->assertSame('waiting', $run['status']);
        $this->assertSame('retry', $run['waiting_for']);
        $this->assertSame('waiting', $step['status']);
        $this->assertSame('HTTP 503', $step['error']);
        $this->assertSame(['step_execution_id = ?' => 3], $where);
        $minutes = (strtotime($step['resume_at'] . ' UTC') - time()) / 60;
        $this->assertTrue($minutes > 29 && $minutes <= 30);
        $this->assertSame([[[7], 'failed', null, 's2', 'HTTP 503']], $this->history->events);
        $this->assertSame([], $this->executor->failed);
    }

    public function testTheFirstOneIsTold(): void
    {
        $step = ['step_execution_id' => '3', 'step_key' => 's2', 'attempts' => '0', 'error' => null];
        $this->handle($step);
        $this->assertSame([[RetryLater::EVENT_FIRST, 's2', 'no answer for ***api***']], $this->events);

        $this->resource->affected = [1, 1, 0]; // somebody was told in the last week
        $this->handle($step);
        $this->execution->setMode('dry_run');
        $this->handle($step);
        $this->assertCount(1, $this->events);
    }

    public function testGivesUpAfterTheLastAttempt(): void
    {
        $this->handle(['step_execution_id' => '3', 'step_key' => 's2', 'attempts' => '3', 'error' => 'HTTP 503']);

        $this->assertSame([], $this->resource->updates);
        $this->assertSame([7 => 'HTTP 503'], $this->executor->failed);
    }

    public function testARunThatFailedOutsideOfAStepEnds(): void
    {
        $this->handle(false);

        $this->assertSame([7 => 'no answer for ***api***'], $this->executor->failed);
    }

    public function testACancelledRunStaysCancelled(): void
    {
        $this->resource->affected = [0];
        $this->handle(['step_execution_id' => '3', 'step_key' => 's2', 'attempts' => '0', 'error' => null]);

        $this->assertSame('skipped', $this->resource->updates[1][1]['status']);
        $this->assertFalse(isset($this->resource->updates[1][1]['resume_at']));
        $this->assertSame([], $this->executor->failed);
    }
}
