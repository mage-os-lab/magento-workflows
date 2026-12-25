<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Model;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\DataObject;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Model\Aggregation\BatchContextBuilder;
use MageOS\Workflows\Model\Aggregation\ItemProjector;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\Workflows\Model\Rule\Hydrator\EntityDataConverter;
use MageOS\Workflows\Test\Unit\Stub\StubMembership;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsScheduler\Model\ConditionToSearchCriteria;
use MageOS\WorkflowsScheduler\Model\QueryRunner;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\PlainFilterBuilder;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\PlainFilterGroupBuilder;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\StubDataObjectConverter;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\WorkflowStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * One run per matching record, ever, and one run without a record when the
 * workflow asks for none.
 */
class QueryRunnerPerRecordTest extends TestCase
{
    /** @var array<int, array<string, mixed>> status by order ID */
    public array $orders = [];

    /** @var array<int, true> */
    public array $done = [];

    /** @var array<int, array<string, mixed>> */
    public array $payloads = [];

    public bool $accept = true;

    /** How often loaded records were dropped from memory */
    public int $cleaned = 0;

    private function start(?string $status, int $cap = 5000, string $entityType = 'sales_order'): void
    {
        $workflow = new WorkflowStub([
            'workflow_id' => 7,
            'entity_type' => $entityType,
            'conditions_serialized' => $status,
        ]);
        $this->queryRunner($cap)->run($workflow, null, ['scheduled_at' => '2026-12-24 09:00:00']);
    }

    private function queryRunner(int $cap): QueryRunner
    {
        $test = $this;
        $connection = new class ($test) {
            public function __construct(private readonly QueryRunnerPerRecordTest $test)
            {
            }

            public function select(): object
            {
                return new class {
                    public function from(): self
                    {
                        return $this;
                    }

                    public function where(): self
                    {
                        return $this;
                    }

                    public function assemble(): string
                    {
                        return 'SELECT done';
                    }
                };
            }

            /** @param array{workflow_id: int, entity_id: int} $row */
            public function insertOnDuplicate(string $table, array $row): void
            {
                $this->test->done[$row['entity_id']] = true;
            }
        };
        $repository = new class ($test) {
            public function __construct(private readonly QueryRunnerPerRecordTest $test)
            {
            }

            public function getList(object $criteria): object
            {
                $below = PHP_INT_MAX;
                foreach ($criteria->groups as $group) {
                    [$filter] = $group->getFilters();
                    if ($filter->getConditionType() === 'lt') {
                        $below = $filter->getValue();
                    }
                }
                $items = [];
                foreach ($this->test->orders as $id => $status) {
                    if ($id < $below && !isset($this->test->done[$id])) {
                        $items[$id] = new DataObject(['entity_id' => $id, 'status' => $status, 'store_id' => 1]);
                    }
                }
                krsort($items);
                return new DataObject(['items' => array_slice($items, 0, $criteria->size)]);
            }
        };
        $criteriaBuilder = new class extends SearchCriteriaBuilder {
            /** @var object[] */
            public array $groups = [];
            public int $size = 0;

            public function __construct()
            {
            }

            public function setFilterGroups($groups)
            {
                $this->groups = $groups;
                return $this;
            }

            public function setSortOrders($orders)
            {
                return $this;
            }

            public function setPageSize($size)
            {
                $this->size = $size;
                return $this;
            }

            public function create()
            {
                return $this;
            }
        };
        $sortOrderBuilder = new class extends SortOrderBuilder {
            public function __construct()
            {
            }

            public function create()
            {
                return new SortOrder();
            }

            public function setField($field)
            {
                return $this;
            }

            public function setDirection($direction)
            {
                return $this;
            }
        };
        $noFilters = new class extends ConditionToSearchCriteria {
            public function __construct()
            {
            }

            public function getFilterGroups(?string $conditionsSerialized, string $entityType): array
            {
                return [];
            }
        };
        // The "condition" is the wanted status
        $evaluator = new class extends ConditionEvaluator {
            public function __construct()
            {
            }

            public function evaluateSerialized(
                string $conditionsSerialized,
                string $entityType,
                ExecutionContext $ctx,
                bool $revalidateEntity
            ): bool {
                return $ctx->getTrigger()['status'] === $conditionsSerialized;
            }
        };
        $contextFactory = new class extends SimulationContextFactory {
            public function __construct()
            {
            }

            public function create(
                int $workflowId,
                string $entityType,
                int $entityId,
                int $storeId,
                array $trigger,
                string $workflowName
            ): ExecutionContext {
                return new ExecutionContext(new WorkflowExecutionStub(), $trigger);
            }
        };
        $dispatcher = new class ($test) implements DispatcherInterface {
            public function __construct(private readonly QueryRunnerPerRecordTest $test)
            {
            }

            public function dispatch(
                int $workflowId,
                array $triggerPayload,
                string $triggerType = 'event',
                int $chainDepth = 0
            ): ?WorkflowExecutionInterface {
                $this->test->payloads[] = $triggerPayload;
                return $this->test->accept ? new WorkflowExecutionStub() : null;
            }

            public function resumeWaiting(int $workflowId, string $event, array $eventPayload): int
            {
                return 0;
            }
        };

        $cache = new class ($test) {
            public function __construct(private readonly QueryRunnerPerRecordTest $test)
            {
            }

            public function _resetState(): void
            {
                $this->test->cleaned++;
            }
        };

        return new QueryRunner(
            $dispatcher,
            $noFilters,
            $criteriaBuilder,
            new PlainFilterBuilder(),
            new PlainFilterGroupBuilder(),
            $sortOrderBuilder,
            new StubScopeConfig(['mageos_workflows/scheduler/match_cap' => $cap]),
            new NullLogger(),
            new FakeResourceConnection($connection),
            $evaluator,
            $contextFactory,
            new StubStoreManager(),
            new EntityCacheCleaner([$cache]),
            new EntityDataConverter(new StubDataObjectConverter()),
            new StubMembership(),
            new ItemProjector(),
            new BatchContextBuilder(),
            ['sales_order' => $repository]
        );
    }

    public function testRecordsOfAPageDoNotStayInMemory(): void
    {
        $this->orders = array_fill(1, 1200, 'pending');
        $this->start('complete');

        $this->assertSame(3, $this->cleaned);
    }

    public function testEveryRecordGetsOneRun(): void
    {
        $this->orders = [1 => 'pending', 2 => 'complete', 3 => 'pending'];
        $this->start('pending');
        $this->start('pending');

        $this->assertSame([3, 1], array_column($this->payloads, 'entity_id'));
        $this->assertSame('2026-12-24 09:00:00', $this->payloads[0]['scheduled_at']);
    }

    public function testARecordThatStartsToMatchLaterIsFound(): void
    {
        $this->orders = [1 => 'pending', 2 => 'processing'];
        $this->start('processing');
        $this->orders[1] = 'processing';
        $this->start('processing');

        $this->assertSame([2, 1], array_column($this->payloads, 'entity_id'));
    }

    public function testLooksBeyondTheFirstPage(): void
    {
        $this->orders = [1 => 'pending'] + array_fill(2, 1200, 'complete');
        $this->start('pending');

        $this->assertSame([1], array_column($this->payloads, 'entity_id'));
    }

    public function testTheCapLeavesTheRestForTheNextRun(): void
    {
        $this->orders = array_fill(1, 5, 'pending');
        $this->start('pending', 3);
        $this->assertCount(3, $this->payloads);

        $this->start('pending', 3);
        $this->assertSame([5, 4, 3, 2, 1], array_column($this->payloads, 'entity_id'));
    }

    public function testASuppressedRunIsTriedAgain(): void
    {
        $this->orders = [1 => 'pending'];
        $this->accept = false;
        $this->start('pending');
        $this->accept = true;
        $this->start('pending');

        $this->assertCount(2, $this->payloads);
    }

    public function testWithoutARecordItRunsOnce(): void
    {
        $this->orders = [1 => 'pending', 2 => 'pending'];
        $this->start(null, 5000, 'none');

        $this->assertSame([['scheduled_at' => '2026-12-24 09:00:00']], $this->payloads);
    }
}
