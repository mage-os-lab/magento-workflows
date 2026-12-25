<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Execution;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Test\Unit\Stub\InMemoryWorkflows;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\RecordingRunHistory;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubPauseSwitch;
use MageOS\Workflows\Test\Unit\Stub\StubRecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RunControlTest extends TestCase
{
    private const TRIGGER = ['entity_id' => 9, 'grand_total' => 120, 'status' => 'pending'];

    private InMemoryWorkflows $workflows;

    private RecordingResourceConnection $resource;

    private RecordingRunHistory $history;
    private StubPauseSwitch $pauseSwitch;
    private StubRecordAccess $access;

    /** @var object{started: array<int, array{0: int, 1: array<string, mixed>, 2: string}>} */
    private object $dispatcher;

    private WorkflowExecutionStub $execution;

    /** @var array<string, DataObject> */
    private array $records;

    /** @var string[] */
    private array $log = [];
    /** @var array<string, bool> */
    private array $locks = [];

    /** @var ApprovalTaskManagerInterface&object{closed: int[]} */
    private ApprovalTaskManagerInterface $approvals;

    public function setUp(): void
    {
        $this->locks = [];
        $this->records = ['sales_order:9' => new DataObject(['entity_id' => 9, 'store_id' => '2'])];
        $this->approvals = new class () implements ApprovalTaskManagerInterface {
            /** @var int[] */
            public array $closed = [];

            public function createTask(
                WorkflowExecutionInterface $execution,
                string $stepKey,
                string $title,
                string $instructions,
                string $dueAt,
                ?string $assigneeRole
            ): string {
                return '';
            }

            public function expireTask(int $executionId, string $stepKey): void
            {
            }

            public function orphanTasks(int $executionId): void
            {
                $this->closed[] = $executionId;
            }
        };
        $this->workflows = new InMemoryWorkflows();
        $this->workflows->rows[3] = [
            'workflow_id' => 3,
            'name' => 'Big orders',
            'status' => WorkflowInterface::STATUS_ENABLED,
            'version' => 2,
            'entity_type' => 'sales_order',
        ];
        $this->resource = new RecordingResourceConnection();
        $this->history = new RecordingRunHistory();
        $this->pauseSwitch = new StubPauseSwitch();
        $this->access = new StubRecordAccess();
        $this->execution = new WorkflowExecutionStub('uuid', 9, 1);
        $this->execution->setExecutionId(50)->setWorkflowId(3)
            ->setStatus(WorkflowExecutionInterface::STATUS_FAILED)
            ->setTriggerType('event')
            ->setContext((string) json_encode([
                'trigger' => self::TRIGGER,
                'steps' => ['a' => ['sent' => true]],
                'workflow' => ['entity_type' => 'sales_order'],
            ]));
        $this->dispatcher = new class () extends Dispatcher {
            public array $started = [];

            /** @var int[] */
            public array $resumed = [];

            public bool $inScope = true;

            public function resume(int $executionId): void
            {
                $this->resumed[] = $executionId;
            }

            public function __construct()
            {
            }

            public function matchesScope(WorkflowInterface $workflow, array $payload): bool
            {
                return $this->inScope;
            }

            public function start(
                WorkflowInterface $workflow,
                array $triggerPayload,
                string $triggerType,
                int $chainDepth = 0
            ): WorkflowExecutionInterface {
                $this->started[] = [(int) $workflow->getWorkflowId(), $triggerPayload, $triggerType];
                return (new WorkflowExecutionStub('new', 9, 1))->setExecutionId(51);
            }
        };
    }

    private function control(): RunControl
    {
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
                throw new NoSuchEntityException();
            }

            public function getList(
                \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
            ): \Magento\Framework\Api\SearchResultsInterface {
                throw new \RuntimeException('not used');
            }
        };
        $records = new StubHydrationProvider($this->records);
        return new RunControl(
            $this->workflows->repository(),
            $repository,
            $this->dispatcher,
            $this->resource,
            $this->workflows->author(),
            $records,
            new class ($this->log) extends NullLogger {
                /**
                 * @param string[] $log
                 */
                public function __construct(private array &$log)
                {
                }

                public function info($message, array $context = []): void
                {
                    $this->log[] = (string) $message;
                }
            },
            new class ($this->locks) implements LockManagerInterface {
                /**
                 * @param array<string, bool> $locks
                 */
                public function __construct(private array &$locks)
                {
                }

                public function lock(string $name, int $timeout = -1): bool
                {
                    return !isset($this->locks[$name]) && ($this->locks[$name] = true);
                }

                public function unlock(string $name): bool
                {
                    unset($this->locks[$name]);
                    return true;
                }

                public function isLocked(string $name): bool
                {
                    return isset($this->locks[$name]);
                }
            },
            $this->history,
            $this->pauseSwitch,
            $this->access,
            new TriggerPayload(new StubTriggerRegistry(), $records, $this->access),
            $this->approvals
        );
    }

    public function testStartsForARecordInItsStore(): void
    {
        $this->assertSame(51, $this->control()->start(3, 9));
        $this->control()->start(3, 9, ['rating' => 2.0, 'entity_id' => 8, 'store_id' => 1]);
        $this->assertSame([
            [3, ['entity_id' => 9, 'store_id' => 2], 'manual'],
            [3, ['entity_id' => 9, 'store_id' => 2, 'rating' => 2.0], 'manual'],
        ], $this->dispatcher->started);
    }

    public function testNobodyStartsAWorkflowForRecordsTheyMayNotSee(): void
    {
        $this->access = new StubRecordAccess(true, ['sales_order']);

        // The same answer whether the order exists or not
        $this->assertRefused('permission', fn () => $this->control()->start(3, 9));
        $this->assertRefused('permission', fn () => $this->control()->start(3, 12345));
        $this->assertSame([], $this->dispatcher->started);
    }

    public function testNothingStartsWhileAllWorkflowsArePaused(): void
    {
        $this->pauseSwitch->isPaused = true;

        $this->expectException(LocalizedException::class);
        $this->control()->start(3, 9);
    }

    public function testStartsWithoutARecordIfTheWorkflowNeedsNone(): void
    {
        $this->assertRefused('Choose what', fn () => $this->control()->start(3, null));

        $this->workflows->rows[3]['entity_type'] = 'none';
        $this->assertSame(51, $this->control()->start(3, null));
        $this->assertSame([[3, [], 'manual']], $this->dispatcher->started);
    }

    public function testSaysInTheLogWhoStartedWhatForWhichRecords(): void
    {
        $this->assertSame(
            ['started' => 1, 'refused' => ['Record 8 doesn\'t exist.']],
            $this->control()->startForAll(3, [8, 9])
        );
        $this->assertSame(['Workflow 3 started by anna for 1 of 2 selected records: 9'], $this->log);
    }

    public function testRefusesUnknownRecordsAndOtherWebsites(): void
    {
        $this->assertRefused('Record 8', fn () => $this->control()->start(3, 8));

        $this->dispatcher->inScope = false;
        $this->assertRefused('website of record 9', fn () => $this->control()->start(3, 9));
    }

    public function testARetryStartsAgainWithTheOriginalData(): void
    {
        $this->assertSame(51, $this->control()->retry(50));

        $this->assertSame([[3, self::TRIGGER, 'event']], $this->dispatcher->started);
        [[, $data, $where]] = $this->resource->updates;
        $this->assertSame(['retry_of' => 50, 'started_by' => 'anna'], $data);
        $this->assertSame(['execution_id = ?' => 51], $where);
    }

    public function testARetryKnowsTheRecordAsItIsNow(): void
    {
        $this->records['sales_order:9'] = new DataObject(['entity_id' => 9, 'status' => 'canceled']);
        $this->execution->setContext((string) json_encode([
            'trigger' => self::TRIGGER + ['comment' => 'Please hurry', 'coupon_code' => 'OLD'],
            'workflow' => ['entity_type' => 'sales_order', 'event_fields' => ['comment']],
        ]));

        $this->control()->retry(50);
        $this->assertEquals(
            ['entity_id' => 9, 'status' => 'canceled', 'comment' => 'Please hurry'],
            $this->dispatcher->started[0][1]
        );
    }

    public function testDoesNotRetryForADeletedRecord(): void
    {
        $this->records = ['sales_order:8' => new DataObject(['entity_id' => 8])];

        $this->assertRefused('was deleted', fn () => $this->control()->retry(50));
    }

    public function testDoesNotRetryTwice(): void
    {
        $this->resource->answers = ['60'];

        $this->assertRefused('already started over', fn () => $this->control()->retry(50));
    }

    public function testTwoRetriesAtTheSameTimeStartOneRun(): void
    {
        $this->locks['mageos_workflow_retry_50'] = true;
        $this->assertRefused('already started over', fn () => $this->control()->retry(50));

        $this->locks = [];
        $this->control()->retry(50);
        $this->assertSame([], $this->locks);
    }

    public function testDoesNotRetryARunThatWorkedOrATest(): void
    {
        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_COMPLETE);
        $this->assertRefused('Only failed', fn () => $this->control()->retry(50));

        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_FAILED);
        $this->execution->setMode(WorkflowExecutionInterface::MODE_DRY_RUN);
        $this->assertRefused('Only failed', fn () => $this->control()->retry(50));
    }

    public function testStartsNothingWhileTheWorkflowIsOff(): void
    {
        $this->workflows->rows[3]['status'] = WorkflowInterface::STATUS_DISABLED;

        $this->assertRefused('"Big orders" is off', fn () => $this->control()->retry(50));
        $this->assertRefused('"Big orders" is off', fn () => $this->control()->start(3, 9));
    }

    public function testDoesNotRetryForAnotherKindOfRecord(): void
    {
        $this->workflows->rows[3]['entity_type'] = 'customer';

        $this->assertRefused('another kind of record', fn () => $this->control()->retry(50));
    }

    public function testNobodyRepeatsARunForARecordTheyMayNotSee(): void
    {
        $this->setLiveSteps(['a' => '', 'b' => '']);
        $this->execution->setCurrentStep('b');
        $this->access = new StubRecordAccess(true, ['sales_order']);

        $this->assertRefused('permission', fn () => $this->control()->retry(50));
        $this->assertRefused('permission', fn () => $this->control()->continue(50));
        $this->assertSame([[], []], [$this->dispatcher->started, $this->dispatcher->resumed]);
    }

    public function testContinuesAtTheStepThatFailedWithTheLiveVersion(): void
    {
        $live = $this->setLiveSteps(['a' => 'Send it', 'b' => 'Refund']);
        $this->execution->setCurrentStep('b');
        $this->assertSame('Refund', $this->control()->getNextStep($this->execution)['title']);

        $this->control()->continue(50);

        $this->assertSame([50], $this->dispatcher->resumed);
        $this->assertSame([], $this->dispatcher->started);
        [[, $run, $where], [, $step, $whereStep]] = $this->resource->updates;
        $this->assertTrue(strtotime($run['queued_at'] . ' UTC') > time() - 60);
        unset($run['queued_at']);
        $this->assertSame([
            'status' => 'pending',
            'completed_at' => null,
            'waiting_for' => null,
            'workflow_version' => 2,
            'definition_snapshot' => $live,
        ], $run);
        $this->assertSame('failed', $where['status = ?']);
        $this->assertSame(['attempts' => 0], $step);
        $this->assertSame('b', $whereStep['step_key = ?']);
        $this->assertSame([[[50], 'continued', 'anna', 'b', null]], $this->history->events);
    }

    public function testContinuesOnlyOnceAndOnlyAtAStepThatStillExists(): void
    {
        $this->setLiveSteps(['a' => '']);
        $this->execution->setCurrentStep('a');
        $this->resource->affected = [0];
        $this->assertFalse($this->control()->continue(50));
        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_PENDING);
        $this->assertFalse($this->control()->continue(50), 'The second click');
        $this->assertSame([], $this->dispatcher->resumed);

        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_FAILED);
        $this->execution->setCurrentStep('gone');
        $this->assertRefused('Start it over instead', fn () => $this->control()->continue(50));
        $this->execution->setCurrentStep(null);
        $this->assertRefused('Start it over instead', fn () => $this->control()->continue(50));
        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_COMPLETE);
        $this->assertRefused('Only failed', fn () => $this->control()->continue(50));
    }

    public function testARunThatWaitsAfterAnErrorGoesOnRightAwayWithTheLiveVersion(): void
    {
        $live = $this->setLiveSteps(['a' => 'Send it']);
        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_WAITING)->setCurrentStep('a');
        $this->execution->setWaitingFor(WorkflowExecutionInterface::WAITING_FOR_TIME);
        $this->assertRefused('Only failed', fn () => $this->control()->continue(50));

        $this->execution->setWaitingFor(WorkflowExecutionInterface::WAITING_FOR_RETRY);
        // It would go on by itself although the workflow is off
        $this->workflows->rows[3]['status'] = WorkflowInterface::STATUS_DISABLED;
        $this->assertTrue($this->control()->continue(50));

        $this->assertSame([50], $this->dispatcher->resumed);
        [[, $run, $where], [, $step]] = $this->resource->updates;
        $this->assertSame($live, $run['definition_snapshot']);
        $this->assertSame('waiting', $where['status = ?']);
        $this->assertSame(['attempts' => 0], $step);
        $this->assertRefused('Only failed', fn () => $this->control()->retry(50));
    }

    public function testARunWhoseStepWasRemovedCantBeTriedAgain(): void
    {
        $this->setLiveSteps(['a' => '']);
        $this->execution->setStatus(WorkflowExecutionInterface::STATUS_WAITING)->setCurrentStep('gone');
        $this->execution->setWaitingFor(WorkflowExecutionInterface::WAITING_FOR_RETRY);

        $this->assertRefused('no longer in the workflow', fn () => $this->control()->continue(50));
        $this->resource->answers = [['50', '51']];
        $this->assertSame([
            'started' => 0,
            'refused' => [
                'The step where this run stopped is no longer in the workflow. Cancel the run, then start it over.',
            ],
            'isLimited' => false,
        ], $this->control()->continueAll(3));
    }

    public function testCountsOpenRunsAndThoseThatWaitAfterAnError(): void
    {
        $this->resource->answers = [['open' => '5', 'retrying' => '2']];

        $this->assertSame(['going' => 3, 'retrying' => 2], $this->control()->countOpen(3));
    }

    /**
     * @param array<string, string> $titles
     */
    private function setLiveSteps(array $titles): string
    {
        return $this->workflows->rows[3]['definition'] = (string) json_encode([
            'schema' => 1,
            'entry' => 'a',
            'steps' => array_map(static fn (): array => ['type' => 'action', 'action' => 'x', 'next' => null], $titles),
            'ui' => ['nodes' => array_map(static fn (string $title): array => ['title' => $title], $titles)],
        ]);
    }

    public function testCancelLeavesFinishedRunsAlone(): void
    {
        $this->resource->answers = [[50 => '0']];
        $this->assertTrue($this->control()->cancel(50));
        $this->assertSame('cancelled', $this->resource->updates[0][1]['status']);
        $this->assertSame('skipped', $this->resource->updates[1][1]['status']);
        $this->assertSame([[[50], 'cancelled', 'anna', null, null]], $this->history->events);

        $this->resource->updates = [];
        $this->assertFalse($this->control()->cancel(50));
        $this->assertSame([], $this->resource->updates);
    }

    public function testCancelsThousandsOfRunsInBatches(): void
    {
        $ids = range(1, 2500);
        $this->resource->answers = [
            $ids,
            [1 => '0', 2 => '1'] + array_fill_keys(range(3, 1000), '0'),
            array_fill_keys(range(1001, 2000), '0'),
            array_fill_keys(range(2001, 2400), '0'),
        ];

        $this->assertSame(2400, $this->control()->cancelAll(3));
        $this->assertCount(6, $this->resource->updates);
        $this->assertSame([2], $this->approvals->closed);
    }

    private function assertRefused(string $message, callable $call): void
    {
        try {
            $call();
        } catch (LocalizedException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertSame([], $this->dispatcher->started);
            return;
        }
        $this->fail('Expected a refusal');
    }
}
