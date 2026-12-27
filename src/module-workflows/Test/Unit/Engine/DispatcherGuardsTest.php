<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Engine;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterfaceFactory;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Aggregation\BatchAccumulator;
use MageOS\Workflows\Model\Aggregation\CronSchedule;
use MageOS\Workflows\Model\Aggregation\ItemProjector;
use MageOS\Workflows\Model\Aggregation\WindowKeyCalculator;
use MageOS\Workflows\Model\Engine\ChainGuard;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Engine\WebsiteScope;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\Workflows\Model\Execution\ExecutionBuilder;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\Workflows\Test\Unit\Stub\FakeBatchStore;
use MageOS\Workflows\Test\Unit\Stub\StubMembership;
use MageOS\Workflows\Test\Unit\Stub\StubPauseSwitch;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\Workflows\Test\Unit\Stub\WorkflowStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Dispatch-layer guards (docs/07-actions.md "Loop prevention, storms, and
 * circuit breaking", docs/08-execution-model.md):
 *
 *  - Loop guard: chain_depth beyond loop_guard_depth skips dispatch and logs
 *    "loop_suppressed"; a depth AT the limit still dispatches.
 *  - Atomic debounce for event IDs: the unique-key INSERT on (workflow_id, entity_id,
 *    time_bucket) treats duplicate-key as debounced — cleanly, whether the
 *    driver surfaces AlreadyExistsException or a raw "Duplicate entry" error.
 *    Any other DB error still escapes (a broken DB must not look like a
 *    debounce).
 *  - Website scope: an entity whose store maps to a website outside the
 *    workflow's website_ids is skipped before the debounce write / execution
 *    creation (condition evaluation happens later, in the async executor).
 *  - Status gate: disabled/suspended workflows never dispatch; shadow-status
 *    workflows still dispatch (side effects are simulated at execute time,
 *    keyed off workflow status — the dispatcher must let them through).
 */
class DispatcherGuardsTest extends TestCase
{
    private WorkflowSuppression $suppression;

    private GuardRecordingLogger $logger;

    private GuardFakeConnection $connection;

    private WorkflowChain $workflowChain;

    /** @var object publisher fake exposing $published */
    private object $publisherFake;

    /** @var object execution repository fake exposing $saved */
    private object $executionRepositoryFake;

    public function setUp(): void
    {
        // The generated WorkflowExecutionInterfaceFactory stand-in is declared
        // inside DispatcherTest.php (bracketed multi-namespace technique, see
        // the NOTE there); force that file to load before we type against it.
        \class_exists(\MageOS\Workflows\Test\Unit\Model\Engine\DispatcherTest::class);

        $this->suppression = new WorkflowSuppression(new StubPauseSwitch());
        $this->logger = new GuardRecordingLogger();
        $this->connection = new GuardFakeConnection();
        $this->workflowChain = new WorkflowChain();
    }

    public function tearDown(): void
    {
        // Defensive: never let a leftover suppression depth leak into the
        // next test file (mirrors DispatcherTest's cleanup).
        while ($this->suppression->isSuppressed()) {
            WorkflowSuppression::restore();
        }
    }

    private function workflow(): WorkflowStub
    {
        return (new WorkflowStub(42))
            ->setStatus(WorkflowInterface::STATUS_ENABLED)
            ->setEntityType('sales_order')
            ->setName('Order follow-up')
            ->setLoopGuardDepth(1);
    }

    private function dispatcher(WorkflowStub $workflow, int $websiteOfEveryStore = 1): Dispatcher
    {
        $workflowRepository = new class ($workflow) implements WorkflowRepositoryInterface {
            public function __construct(private readonly WorkflowInterface $workflow)
            {
            }

            public function save(WorkflowInterface $workflow): WorkflowInterface
            {
                return $workflow;
            }

            public function getById(int $workflowId): WorkflowInterface
            {
                return $this->workflow;
            }

            public function getList(
                \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
            ): \Magento\Framework\Api\SearchResultsInterface {
                throw new \RuntimeException('not used');
            }

            public function delete(WorkflowInterface $workflow): bool
            {
                return true;
            }

            public function deleteById(int $workflowId): bool
            {
                return true;
            }
        };

        $this->executionRepositoryFake = new class implements WorkflowExecutionRepositoryInterface {
            public ?\Exception $exception = null;

            /** @var WorkflowExecutionInterface[] */
            public array $saved = [];

            public function save(WorkflowExecutionInterface $execution): WorkflowExecutionInterface
            {
                if ($this->exception !== null) {
                    throw $this->exception;
                }
                $this->saved[] = $execution;
                return $execution;
            }

            public function getById(int $executionId): WorkflowExecutionInterface
            {
                throw new \RuntimeException('not used');
            }

            public function getByUuid(string $uuid): WorkflowExecutionInterface
            {
                throw new \RuntimeException('not used');
            }

            public function getList(
                \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
            ): \Magento\Framework\Api\SearchResultsInterface {
                throw new \RuntimeException('not used');
            }
        };

        $this->publisherFake = new class implements PublisherInterface {
            public ?\Exception $exception = null;

            /** @var array<int, array{topic: string, data: mixed}> */
            public array $published = [];

            public function publish($topicName, $data)
            {
                if ($this->exception !== null) {
                    throw $this->exception;
                }
                $this->published[] = ['topic' => $topicName, 'data' => $data];
                return null;
            }
        };

        return new Dispatcher(
            $workflowRepository,
            $this->executionRepositoryFake,
            new ExecutionBuilder(new WorkflowExecutionInterfaceFactory(
                static fn (array $data = []): WorkflowExecutionInterface => new WorkflowExecutionStub()
            )),
            $this->suppression,
            new WebsiteScope(new StubStoreManager($websiteOfEveryStore)),
            new StubScopeConfig(),
            new GuardFakeResourceConnection($this->connection),
            $this->publisherFake,
            $this->logger,
            $this->workflowChain,
            new BatchAccumulator(
                new FakeBatchStore(),
                new StubMembership(),
                new ItemProjector(),
                new WindowKeyCalculator(new CronSchedule()),
                new NullLogger()
            ),
            new ChainGuard(new GuardFakeResourceConnection($this->connection))
        );
    }

    // ------------------------------------------------------------------
    // Loop guard
    // ------------------------------------------------------------------

    public function testChainDepthBeyondLoopGuardDepthIsNotDispatched(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5], 'event', 2);

        $this->assertNull($execution);
        $this->assertCount(0, $this->executionRepositoryFake->saved);
        $this->assertCount(0, $this->publisherFake->published);
    }

    public function testLoopSuppressionProducesALoopSuppressedLogRecord(): void
    {
        $this->dispatcher($this->workflow())->dispatch(42, ['entity_id' => 5], 'event', 2);

        $this->assertStringContainsString('loop_suppressed', $this->logger->allMessages());
    }

    public function testChainDepthAtTheLoopGuardDepthStillDispatches(): void
    {
        // The guard is "exceeding loop_guard_depth" (docs/07): equal depth passes.
        $execution = $this->dispatcher($this->workflow())->dispatch(42, ['entity_id' => 5], 'event', 1);

        $this->assertNotNull($execution);
        $this->assertCount(1, $this->publisherFake->published);
        $this->assertStringNotContainsString('loop_suppressed', $this->logger->allMessages());
    }

    public function testWorkflowDoesNotStartItselfAgain(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());
        $execution = null;
        $this->workflowChain->follow([42], static function () use ($dispatcher, &$execution): void {
            $execution = $dispatcher->dispatch(42, ['entity_id' => 5]);
        });

        $this->assertNull($execution);
        $this->assertStringContainsString('loop_suppressed', $this->logger->allMessages());
    }

    public function testLongChainOfOtherWorkflowsIsNoLoop(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());
        $execution = null;
        $this->workflowChain->follow([7, 8, 9], static function () use ($dispatcher, &$execution): void {
            $execution = $dispatcher->dispatch(42, ['entity_id' => 5]);
        });

        $this->assertNotNull($execution);
        $this->assertSame(3, $execution->getChainDepth());
        $this->assertSame([7, 8, 9], json_decode((string) $execution->getContext(), true)['workflow']['chain']);
    }

    public function testHigherLoopGuardDepthAllowsMoreRunsInAChain(): void
    {
        $dispatcher = $this->dispatcher($this->workflow()->setLoopGuardDepth(2));
        $results = [];
        foreach ([[42], [42, 42]] as $chain) {
            $this->workflowChain->follow($chain, static function () use ($dispatcher, &$results): void {
                $results[] = $dispatcher->dispatch(42, ['entity_id' => 5]) !== null;
            });
        }

        $this->assertSame([true, false], $results);
    }

    // ------------------------------------------------------------------
    // Atomic debounce
    // ------------------------------------------------------------------

    public function testDuplicateKeyExceptionOnDebounceInsertDebouncesCleanly(): void
    {
        $this->connection->insertException = new AlreadyExistsException();
        $dispatcher = $this->dispatcher($this->workflow());

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5, 'event_id' => 'repeated']);

        $this->assertNull($execution);
        $this->assertCount(0, $this->executionRepositoryFake->saved);
        $this->assertCount(0, $this->publisherFake->published);
    }

    public function testRawDriverDuplicateEntryErrorAlsoDebouncesCleanly(): void
    {
        // Not every adapter wraps the unique-constraint violation nicely; the
        // debounce must still swallow a raw SQLSTATE 23000 "Duplicate entry".
        $this->connection->insertException = new \Exception(
            "SQLSTATE[23000]: Integrity constraint violation: 1062 "
            . "Duplicate entry '42-5-29123456' for key 'MAGEOS_WORKFLOW_DEBOUNCE_WF_ENTITY_BUCKET'"
        );
        $dispatcher = $this->dispatcher($this->workflow());

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5, 'event_id' => 'repeated']);

        $this->assertNull($execution);
        $this->assertCount(0, $this->executionRepositoryFake->saved);
        $this->assertCount(0, $this->publisherFake->published);
    }

    public function testNonDuplicateDatabaseErrorIsNotSwallowedAsADebounce(): void
    {
        $this->connection->insertException = new \RuntimeException('MySQL server has gone away');
        $dispatcher = $this->dispatcher($this->workflow());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MySQL server has gone away');
        $dispatcher->dispatch(42, ['entity_id' => 5]);
    }

    public function testSurvivingDispatchWritesOneDebounceRowAndPublishes(): void
    {
        $execution = $this->dispatcher($this->workflow())->dispatch(42, ['entity_id' => 5]);

        $this->assertNotNull($execution);
        $this->assertCount(1, $this->connection->inserted);
        $this->assertSame(42, $this->connection->inserted[0]['bind']['workflow_id']);
        $this->assertSame(5, $this->connection->inserted[0]['bind']['entity_id']);
        $this->assertArrayHasKey('time_bucket', $this->connection->inserted[0]['bind']);
        $this->assertCount(1, $this->publisherFake->published);
        $this->assertSame(Dispatcher::TOPIC_EXECUTE, $this->publisherFake->published[0]['topic']);
    }

    public function testOnlyTheSameChangeSharesADebounceKey(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());
        foreach (['holded', 'pending', 'holded'] as $status) {
            $dispatcher->dispatch(42, ['entity_id' => 5, 'to_status' => $status]);
        }
        $keys = array_column(array_column($this->connection->inserted, 'bind'), 'time_bucket');

        $this->assertSame($keys[0], $keys[2]);
        $this->assertFalse($keys[0] === $keys[1]);
    }

    public function testAnEventWithAnIdIsRecognisedHoweverLateItComesAgain(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());
        $origin = ['event' => 'review.status_changed', 'entity_id' => 9, 'event_id' => 'aa11'];
        $payloads = [
            ['entity_id' => 5, 'event_id' => 'aa11'],
            // Fan-out: a delivery has its own trace ID, the event behind it is the same
            ['entity_id' => 5, 'name' => 'A', 'origin' => $origin + ['trace_uuid' => 't1']],
            ['entity_id' => 5, 'name' => 'B', 'origin' => $origin + ['trace_uuid' => 't2']],
            ['entity_id' => 5, 'event_id' => 'bb22'],
        ];
        foreach ($payloads as $payload) {
            $dispatcher->dispatch(42, $payload);
        }
        $keys = array_column(array_column($this->connection->inserted, 'bind'), 'time_bucket');

        $this->assertSame('event:' . hash('md5', 'aa11'), $keys[0]);
        $this->assertSame($keys[0], $keys[1]);
        $this->assertSame($keys[0], $keys[2]);
        $this->assertSame('event:' . hash('md5', 'bb22'), $keys[3]);
        $this->assertSame(0, $this->connection->updates);
    }

    public function testARecentPayloadDoesNotSaveOrPublishAnotherRun(): void
    {
        $this->connection->canClaim = false;
        $result = $this->dispatcher($this->workflow())->dispatch(42, ['entity_id' => 5]);

        $this->assertNull($result);
        $this->assertSame(1, $this->connection->updates);
        $this->assertCount(0, $this->executionRepositoryFake->saved);
        $this->assertCount(0, $this->publisherFake->published);
    }

    public function testAProductAttributeNamedOriginDoesNotHideAChange(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());
        foreach ([10, 12] as $price) {
            $dispatcher->dispatch(42, ['entity_id' => 5, 'origin' => 'Italy', 'price' => $price]);
        }
        $keys = array_column(array_column($this->connection->inserted, 'bind'), 'time_bucket');

        $this->assertCount(2, array_unique($keys));
    }

    public function testTheRunIsSavedTogetherWithItsRepeatMarker(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());
        $dispatcher->dispatch(42, ['entity_id' => 5]);
        $this->assertSame(['begin', 'commit'], $this->connection->log);

        // Without the run there must be no marker, or the next delivery starts nothing
        $this->connection->log = [];
        $this->executionRepositoryFake->exception = new \RuntimeException('Gone away');
        try {
            $dispatcher->dispatch(42, ['entity_id' => 6]);
            $this->fail('The error was hidden');
        } catch (\RuntimeException $e) {
            $this->assertSame(['begin', 'rollback'], $this->connection->log);
        }
    }

    /**
     * LostRuns sends its message again
     */
    public function testARunThatCanNotBeQueuedIsKept(): void
    {
        $dispatcher = $this->dispatcher($this->workflow());
        $this->publisherFake->exception = new \RuntimeException('Queue is down');

        $this->assertNotNull($dispatcher->dispatch(42, ['entity_id' => 5, 'event_id' => 'aa11']));

        $this->assertCount(1, $this->executionRepositoryFake->saved);
        $this->assertSame(['begin', 'commit'], $this->connection->log);
    }

    // ------------------------------------------------------------------
    // Website scope
    // ------------------------------------------------------------------

    public function testEntityOutsideTheWorkflowWebsitesIsSkippedBeforeDebounce(): void
    {
        $workflow = $this->workflow()->setWebsiteIds([2]);
        // Every store resolves to website 1; workflow is scoped to website 2.
        $dispatcher = $this->dispatcher($workflow, 1);

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5, 'store_id' => 3]);

        $this->assertNull($execution);
        // Skipped BEFORE the debounce write and execution creation: no
        // debounce row was even attempted, nothing saved, nothing published.
        $this->assertCount(0, $this->connection->inserted);
        $this->assertCount(0, $this->executionRepositoryFake->saved);
        $this->assertCount(0, $this->publisherFake->published);
    }

    public function testEntityInsideTheWorkflowWebsitesDispatches(): void
    {
        $workflow = $this->workflow()->setWebsiteIds([1, 2]);
        $dispatcher = $this->dispatcher($workflow, 2);

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5, 'store_id' => 3]);

        $this->assertNotNull($execution);
        $this->assertCount(1, $this->publisherFake->published);
    }

    public function testPayloadWithoutStoreIdSkipsTheScopeCheck(): void
    {
        // Documented: no store_id in the payload = the website check is skipped.
        $workflow = $this->workflow()->setWebsiteIds([2]);
        $dispatcher = $this->dispatcher($workflow, 1);

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5]);

        $this->assertNotNull($execution);
    }

    public function testChangeForAllStoresPassesTheScopeCheck(): void
    {
        $dispatcher = $this->dispatcher($this->workflow()->setWebsiteIds([2]), 0);

        $this->assertNotNull($dispatcher->dispatch(42, ['entity_id' => 5, 'store_id' => 0]));
    }

    // ------------------------------------------------------------------
    // Status gate
    // ------------------------------------------------------------------

    public function testDisabledWorkflowNeverDispatches(): void
    {
        $workflow = $this->workflow()->setStatus(WorkflowInterface::STATUS_DISABLED);
        $dispatcher = $this->dispatcher($workflow);

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5]);

        $this->assertNull($execution);
        $this->assertCount(0, $this->connection->inserted);
        $this->assertCount(0, $this->executionRepositoryFake->saved);
        $this->assertCount(0, $this->publisherFake->published);
    }

    public function testSuspendedWorkflowNeverDispatches(): void
    {
        // The circuit breaker parks workflows as suspended (docs/07); the
        // dispatcher must honor that status until an explicit re-enable.
        $workflow = $this->workflow()->setStatus(WorkflowInterface::STATUS_SUSPENDED);
        $dispatcher = $this->dispatcher($workflow);

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5]);

        $this->assertNull($execution);
        $this->assertCount(0, $this->executionRepositoryFake->saved);
    }

    public function testShadowWorkflowStillDispatchesForSimulation(): void
    {
        // Shadow status simulates side effects at execute time (keyed off the
        // workflow's status in the Executor); dispatch must let it through so
        // the simulated run exists at all.
        $workflow = $this->workflow()->setStatus(WorkflowInterface::STATUS_SHADOW);
        $dispatcher = $this->dispatcher($workflow);

        $execution = $dispatcher->dispatch(42, ['entity_id' => 5]);

        $this->assertNotNull($execution);
        $this->assertSame(WorkflowExecutionInterface::STATUS_PENDING, $execution->getStatus());
        $this->assertCount(1, $this->publisherFake->published);
        $this->assertSame(Dispatcher::TOPIC_EXECUTE, $this->publisherFake->published[0]['topic']);
    }
}

/**
 * Debounce-table connection fake: records inserts, optionally throws the
 * configured exception to simulate a unique-key collision (or any DB error).
 */
class GuardFakeConnection
{
    public bool $canClaim = true;
    public int $updates = 0;

    /** @var array<int, array{table: string, bind: array}> */
    public array $inserted = [];

    public ?\Exception $insertException = null;

    /** @var string[] transaction steps and deletes, in order */
    public array $log = [];

    public function beginTransaction(): self
    {
        $this->log[] = 'begin';
        return $this;
    }

    public function commit(): self
    {
        $this->log[] = 'commit';
        return $this;
    }

    public function rollBack(): self
    {
        $this->log[] = 'rollback';
        return $this;
    }

    public function delete($table, array $where)
    {
        $this->log[] = 'delete ' . $table . ' ' . json_encode(array_values($where));
        return 1;
    }

    public function insert($table, array $bind)
    {
        if ($this->insertException !== null) {
            throw $this->insertException;
        }
        $this->inserted[] = ['table' => (string) $table, 'bind' => $bind];
        return 1;
    }

    public function insertOnDuplicate($table, array $data, array $fields): int
    {
        return $this->insert($table, $data);
    }

    public function update($table, array $bind, array $where): int
    {
        $this->updates++;
        return (int) $this->canClaim;
    }
}

class GuardFakeResourceConnection extends ResourceConnection
{
    public function __construct(private readonly GuardFakeConnection $connection)
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this->connection;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return (string) $modelEntity;
    }
}

/**
 * Records every log call as "level: message" so tests can pin documented log
 * markers (e.g. "loop_suppressed") without caring about the exact level API.
 */
class GuardRecordingLogger implements LoggerInterface
{
    /** @var array<int, string> */
    public array $records = [];

    public function allMessages(): string
    {
        return implode("\n", $this->records);
    }

    public function emergency($message, array $context = []): void
    {
        $this->records[] = 'emergency: ' . $message;
    }

    public function alert($message, array $context = []): void
    {
        $this->records[] = 'alert: ' . $message;
    }

    public function critical($message, array $context = []): void
    {
        $this->records[] = 'critical: ' . $message;
    }

    public function error($message, array $context = []): void
    {
        $this->records[] = 'error: ' . $message;
    }

    public function warning($message, array $context = []): void
    {
        $this->records[] = 'warning: ' . $message;
    }

    public function notice($message, array $context = []): void
    {
        $this->records[] = 'notice: ' . $message;
    }

    public function info($message, array $context = []): void
    {
        $this->records[] = 'info: ' . $message;
    }

    public function debug($message, array $context = []): void
    {
        $this->records[] = 'debug: ' . $message;
    }

    public function log($level, $message, array $context = []): void
    {
        $this->records[] = $level . ': ' . $message;
    }
}
