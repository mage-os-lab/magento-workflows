<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Cron;

use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\DataObject;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\WorkflowIndex;
use MageOS\WorkflowsScheduler\Cron\RunScheduledWorkflows;
use MageOS\WorkflowsScheduler\Model\QueryRunner;
use MageOS\WorkflowsScheduler\Model\SchedulePlanner;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FixedScheduleStore;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\InMemoryScheduleState;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\RecordingLogger;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\RecordingQueryRunner;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\WorkflowStub;
use PHPUnit\Framework\TestCase;

/**
 * WorkflowIndex::getScheduledWorkflowIds() gates execute()'s repository
 * query (05/14 risk item): the cron runs every minute, so a store with zero
 * schedule workflows must never reach WorkflowRepositoryInterface::getList().
 * When the index reports at least one ID, the repository getList() call
 * remains the authoritative load (the index only carries IDs, not models).
 */
class RunScheduledWorkflowsTest extends TestCase
{
    /**
     * Test-double WorkflowIndex. Bypasses the real constructor entirely: its
     * dependencies (CacheInterface, SerializerInterface, CollectionFactory)
     * are not available in the standalone runner and are never touched by
     * this stub, which just hands back the configured IDs.
     *
     * @param int[] $ids
     */
    private function workflowIndex(array $ids): WorkflowIndex
    {
        return new class ($ids) extends WorkflowIndex {
            /** @param int[] $ids */
            public function __construct(private readonly array $ids)
            {
            }

            public function getScheduledWorkflowIds(): array
            {
                return $this->ids;
            }
        };
    }

    /**
     * Repository stub that records whether getList() was ever invoked and,
     * when allowed to run, returns the given workflows.
     *
     * @param WorkflowInterface[] $workflows
     */
    private function repository(array $workflows = []): object
    {
        return new class ($workflows) implements WorkflowRepositoryInterface {
            public bool $getListCalled = false;

            /** @param WorkflowInterface[] $workflows */
            public function __construct(private readonly array $workflows)
            {
            }

            public function save(WorkflowInterface $workflow): WorkflowInterface
            {
                throw new \LogicException('not used in this test');
            }

            public function getById(int $workflowId): WorkflowInterface
            {
                throw new \LogicException('not used in this test');
            }

            public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface
            {
                $this->getListCalled = true;

                $workflows = $this->workflows;
                return new class ($workflows) implements SearchResultsInterface {
                    /** @param WorkflowInterface[] $items */
                    public function __construct(private readonly array $items)
                    {
                    }

                    /** @return WorkflowInterface[] */
                    public function getItems(): array
                    {
                        return $this->items;
                    }

                    public function setItems(array $items)
                    {
                        throw new \BadMethodCallException(__METHOD__);
                    }

                    public function getSearchCriteria()
                    {
                        throw new \BadMethodCallException(__METHOD__);
                    }

                    public function setSearchCriteria($searchCriteria)
                    {
                        throw new \BadMethodCallException(__METHOD__);
                    }

                    public function getTotalCount()
                    {
                        throw new \BadMethodCallException(__METHOD__);
                    }

                    public function setTotalCount($totalCount)
                    {
                        throw new \BadMethodCallException(__METHOD__);
                    }
                };
            }

            public function delete(WorkflowInterface $workflow): bool
            {
                throw new \LogicException('not used in this test');
            }

            public function deleteById(int $workflowId): bool
            {
                throw new \LogicException('not used in this test');
            }
        };
    }

    private function searchCriteriaBuilder(): SearchCriteriaBuilder
    {
        return new class extends SearchCriteriaBuilder {
            public function __construct()
            {
            }

            public function create()
            {
                return new class implements SearchCriteriaInterface {
                    public function getFilterGroups()
                    {
                        return [];
                    }

                    public function setFilterGroups(?array $filterGroups = null)
                    {
                        return $this;
                    }

                    public function getSortOrders()
                    {
                        return [];
                    }

                    public function setSortOrders(?array $sortOrders = null)
                    {
                        return $this;
                    }

                    public function getPageSize()
                    {
                        return null;
                    }

                    public function setPageSize($pageSize)
                    {
                        return $this;
                    }

                    public function getCurrentPage()
                    {
                        return null;
                    }

                    public function setCurrentPage($currentPage)
                    {
                        return $this;
                    }
                };
            }

            public function setFilterGroups($groups)
            {
                return $this;
            }

            public function addFilter($field, $value, $conditionType = 'eq')
            {
                return $this;
            }

            public function addFilters($filters)
            {
                return $this;
            }

            public function setPageSize($size)
            {
                return $this;
            }

            public function setCurrentPage($page)
            {
                return $this;
            }

            public function addSortOrder($field, $direction = 'ASC')
            {
                return $this;
            }
        };
    }

    private function filterBuilder(): FilterBuilder
    {
        return new class extends FilterBuilder {
            public function __construct()
            {
            }

            public function create()
            {
                return new DataObject();
            }

            public function setField($field)
            {
                return $this;
            }

            public function setValue($value)
            {
                return $this;
            }

            public function setConditionType($type)
            {
                return $this;
            }
        };
    }

    private function filterGroupBuilder(): FilterGroupBuilder
    {
        return new class extends FilterGroupBuilder {
            public function __construct()
            {
            }

            public function create()
            {
                return new DataObject();
            }

            public function setFilters($filters)
            {
                return $this;
            }
        };
    }

    private function cron(
        WorkflowIndex $index,
        object $repository,
        ?QueryRunner $queryRunner = null,
        ?InMemoryScheduleState $state = null,
        ?RecordingLogger $logger = null
    ): RunScheduledWorkflows {
        $state ??= new InMemoryScheduleState();
        return new RunScheduledWorkflows(
            $repository,
            $this->searchCriteriaBuilder(),
            $this->filterBuilder(),
            $this->filterGroupBuilder(),
            new SchedulePlanner($state, new FixedScheduleStore('UTC')),
            $state,
            $queryRunner ?? new RecordingQueryRunner(),
            $logger ?? new RecordingLogger(),
            $index
        );
    }

    public function testABrokenScheduleDoesNotStopTheOthers(): void
    {
        $queryRunner = new RecordingQueryRunner();
        $logger = new RecordingLogger();
        $daily = '{"rules":[{"every":"day","at":"09:00"}]}';

        $this->cron(
            $this->workflowIndex([1, 2]),
            $this->repository([
                new WorkflowStub(['workflow_id' => 1, 'trigger_ref' => '{"rules":[]}']),
                new WorkflowStub(['workflow_id' => 2, 'trigger_ref' => $daily]),
            ]),
            $queryRunner,
            null,
            $logger
        )->runDue(new \DateTimeImmutable('2026-12-24 09:00:05', new \DateTimeZone('UTC')));

        $this->assertSame([[2, null, ['scheduled_at' => '2026-12-24 09:00:00']]], $queryRunner->calls);
        $this->assertTrue($logger->hasMessageContaining('error', '#1'));
    }

    public function testTheWatermarkOfTheLastDigestIsPassedOn(): void
    {
        $queryRunner = new RecordingQueryRunner('new');
        $state = new InMemoryScheduleState();
        $state->saveWatermark(1, 'old');

        $this->cron(
            $this->workflowIndex([1]),
            $this->repository([
                new WorkflowStub(['workflow_id' => 1, 'trigger_ref' => '{"rules":[{"every":"hour"}]}']),
            ]),
            $queryRunner,
            $state
        )->runDue(new \DateTimeImmutable('2026-12-24 09:00:05', new \DateTimeZone('UTC')));

        $this->assertSame('old', $queryRunner->calls[0][1]);
        $this->assertSame('new', $state->rows[1]['last_run_watermark']);
    }

    public function testEmptyIndexSkipsRepositoryQueryEntirely(): void
    {
        $repository = $this->repository();

        $this->cron($this->workflowIndex([]), $repository)->execute();

        $this->assertFalse(
            $repository->getListCalled,
            'RunScheduledWorkflows must not query the repository when the index reports no schedule workflows'
        );
    }

    public function testNonEmptyIndexStillQueriesTheRepository(): void
    {
        // No workflows actually returned by getList() here: this test only
        // proves the gate does not over-trigger and suppress the real load
        // when the index says there IS at least one schedule workflow.
        $repository = $this->repository([]);

        $this->cron($this->workflowIndex([42]), $repository)->execute();

        $this->assertTrue(
            $repository->getListCalled,
            'RunScheduledWorkflows must still query the repository when the index reports schedule workflows'
        );
    }
}
