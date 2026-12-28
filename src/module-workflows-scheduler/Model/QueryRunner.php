<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Api\SortOrderBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Model\Aggregation\AggregationConfig;
use MageOS\Workflows\Model\Aggregation\BatchContextBuilder;
use MageOS\Workflows\Model\Aggregation\ItemProjector;
use MageOS\Workflows\Model\Aggregation\MembershipEvaluatorInterface;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Rule\ConditionEvaluator;
use MageOS\Workflows\Model\Rule\Hydrator\EntityDataConverter;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use Psr\Log\LoggerInterface;

/**
 * Starts the runs of a scheduled workflow: one without a record, one per
 * matching record, or one digest of all matching records.
 *
 * Per record: every record that matches gets one run, ever. Records that had
 * theirs are remembered (mageos_workflow_schedule_match) and skipped in the
 * query, so a record that only starts to match later is still found. The
 * conditions narrow the query as far as the database can check them, and are
 * then checked in full before a run starts.
 *
 * Collected mode: when the workflow carries a `collected` aggregation
 * config, matches are NOT dispatched one-per-row; their projections are
 * accumulated and one batch execution is dispatched. A watermark keeps rows of
 * the last digest out of the next one.
 *
 * Guard rail: a cap on runs per schedule (config mageos_workflows/scheduler/match_cap,
 * default 5000). The rest follows with the next scheduled run.
 */
class QueryRunner
{
    private const XML_PATH_MATCH_CAP = 'mageos_workflows/scheduler/match_cap';
    private const DEFAULT_MATCH_CAP = 5000;
    private const PAGE_SIZE = 500;

    /** Records looked at per run when the database can't check the conditions, as a multiple of the cap */
    private const SCAN_FACTOR = 10;

    private const MATCH_TABLE = 'mageos_workflow_schedule_match';

    /**
     * @param array<string, object> $repositories entity_type => repository exposing
     *        getList(SearchCriteriaInterface): SearchResultsInterface
     * @param array<string, string> $dtoInterfaces entity_type => DTO interface FQN
     *        for records that EntityDataConverter can't read without it
     */
    public function __construct(
        private readonly DispatcherInterface $dispatcher,
        private readonly ConditionToSearchCriteria $conditionToSearchCriteria,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder,
        private readonly FilterBuilder $filterBuilder,
        private readonly FilterGroupBuilder $filterGroupBuilder,
        private readonly SortOrderBuilder $sortOrderBuilder,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger,
        private readonly ResourceConnection $resourceConnection,
        private readonly ConditionEvaluator $conditionEvaluator,
        private readonly SimulationContextFactory $contextFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly EntityCacheCleaner $entityCacheCleaner,
        private readonly EntityDataConverter $entityDataConverter,
        private readonly MembershipEvaluatorInterface $membershipEvaluator,
        private readonly ItemProjector $itemProjector,
        private readonly BatchContextBuilder $batchContextBuilder,
        private readonly array $repositories = [],
        private readonly array $dtoInterfaces = []
    ) {
    }

    /**
     * What a schedule can go through
     *
     * @return string[]
     */
    public function getEntityTypes(): array
    {
        return array_keys($this->repositories);
    }

    /**
     * @param array<string, mixed> $schedule what the run knows about the schedule, added to every trigger payload
     * @return string|null the watermark to persist for this workflow (unchanged when nothing matched)
     */
    public function run(WorkflowInterface $workflow, ?string $previousWatermark, array $schedule = []): ?string
    {
        $workflowId = (int) $workflow->getWorkflowId();
        $entityType = $workflow->getEntityType();

        if ($entityType === WorkflowInterface::ENTITY_TYPE_NONE) {
            $this->dispatcher->dispatch($workflowId, $schedule, WorkflowInterface::TRIGGER_TYPE_SCHEDULE);
            return $previousWatermark;
        }

        $repository = $this->repositories[$entityType] ?? null;
        if ($repository === null || !method_exists($repository, 'getList')) {
            $this->logger->warning(sprintf(
                'QueryRunner: no queryable repository configured for entity type "%s" (workflow #%d)',
                $entityType,
                $workflowId
            ));
            return $previousWatermark;
        }

        // Per docs: always watermark on created_at for orders, updated_at otherwise.
        $watermarkField = $entityType === 'sales_order' ? 'created_at' : 'updated_at';

        $matchCap = (int) $this->scopeConfig->getValue(self::XML_PATH_MATCH_CAP);
        if ($matchCap <= 0) {
            $matchCap = self::DEFAULT_MATCH_CAP;
        }

        $filterGroups = $this->conditionToSearchCriteria->getFilterGroups(
            $workflow->getConditionsSerialized(),
            $entityType
        );
        $aggregation = $this->collectedConfig($workflow);
        if ($aggregation !== null) {
            $sortOrder = $this->sortOrderBuilder
                ->setField($watermarkField)
                ->setDirection(SortOrder::SORT_ASC)
                ->create();
            return $this->runCollected(
                $workflow,
                $repository,
                $filterGroups,
                $sortOrder,
                $watermarkField,
                $previousWatermark,
                $matchCap,
                $aggregation
            );
        }

        // Workflows from before the match table keep their starting point
        $filterGroups = $this->pageFilterGroups($filterGroups, $watermarkField, $previousWatermark);
        $this->runPerRecord($workflow, $repository, $filterGroups, $matchCap, $schedule);

        return $previousWatermark;
    }

    /**
     * @param FilterGroup[] $filterGroups
     * @param array<string, mixed> $schedule
     */
    private function runPerRecord(
        WorkflowInterface $workflow,
        object $repository,
        array $filterGroups,
        int $matchCap,
        array $schedule
    ): void {
        $workflowId = (int) $workflow->getWorkflowId();
        $filterGroups[] = $this->filterGroup('entity_id', $this->alreadyRun($workflowId), 'nin');
        $storeIds = $this->storeIds($workflow);
        if ($storeIds !== [] && $this->conditionToSearchCriteria->hasColumn($workflow->getEntityType(), 'store_id')) {
            $filterGroups[] = $this->filterGroup('store_id', $storeIds, 'in');
        }
        $newestFirst = $this->sortOrderBuilder->setField('entity_id')->setDirection(SortOrder::SORT_DESC)->create();

        $dispatched = 0;
        $scanned = 0;
        $below = null;
        do {
            $criteria = $this->searchCriteriaBuilder
                ->setFilterGroups($below === null
                    ? $filterGroups
                    : [...$filterGroups, $this->filterGroup('entity_id', $below, 'lt')])
                ->setSortOrders([$newestFirst])
                ->setPageSize(self::PAGE_SIZE)
                ->setCurrentPage(1)
                ->create();
            $items = $repository->getList($criteria)->getItems();

            foreach ($items as $entity) {
                // What belongs to a record, like the items of an order, is loaded when the run starts
                $flat = array_filter($this->toFlatArray($entity, $workflow->getEntityType()), 'is_scalar');
                $entityId = $this->resolveEntityId($entity, $flat);
                if ($entityId === null) {
                    continue;
                }
                $below = $below === null ? $entityId : min($below, $entityId);
                $scanned++;
                if (!$this->matches($workflow, $entityId, $flat)) {
                    continue;
                }
                $execution = $this->dispatcher->dispatch(
                    $workflowId,
                    ['entity_id' => $entityId] + TriggerPayload::withoutSensitiveData($flat) + $schedule,
                    WorkflowInterface::TRIGGER_TYPE_SCHEDULE
                );
                if ($execution !== null) {
                    $this->rememberRun($workflowId, $entityId);
                    $dispatched++;
                }
                if ($dispatched >= $matchCap) {
                    return;
                }
            }
            // Repositories keep every record they loaded, that's gigabytes in a big shop
            $this->entityCacheCleaner->clean();
        } while (count($items) === self::PAGE_SIZE && $scanned < $matchCap * self::SCAN_FACTOR);

        if ($scanned >= $matchCap * self::SCAN_FACTOR) {
            $this->logger->warning(sprintf(
                'Workflow #%d (%s): checked the newest %d records only. Narrow the conditions, for example by date.',
                $workflowId,
                $workflow->getName(),
                $scanned
            ));
        }
    }

    /**
     * @param array<string, mixed> $flat
     */
    private function matches(WorkflowInterface $workflow, int $entityId, array $flat): bool
    {
        $conditions = (string) $workflow->getConditionsSerialized();
        if (trim($conditions) === '') {
            return true;
        }

        return $this->conditionEvaluator->evaluateSerialized(
            $conditions,
            $workflow->getEntityType(),
            $this->contextFactory->create(
                (int) $workflow->getWorkflowId(),
                $workflow->getEntityType(),
                $entityId,
                (int) ($flat['store_id'] ?? 0),
                $flat,
                $workflow->getName()
            ),
            false
        );
    }

    /**
     * An expression, not a list of IDs: it can get long
     */
    private function alreadyRun(int $workflowId): Expression
    {
        $connection = $this->resourceConnection->getConnection();

        return new Expression($connection->select()
            ->from($this->resourceConnection->getTableName(self::MATCH_TABLE), ['entity_id'])
            ->where('workflow_id = ?', $workflowId)
            ->assemble());
    }

    private function rememberRun(int $workflowId, int $entityId): void
    {
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::MATCH_TABLE),
            ['workflow_id' => $workflowId, 'entity_id' => $entityId],
            ['entity_id']
        );
    }

    /**
     * @return int[] stores of the workflow's websites, empty when it runs for all
     */
    private function storeIds(WorkflowInterface $workflow): array
    {
        $websiteIds = array_map('intval', $workflow->getWebsiteIds());
        $storeIds = [];
        foreach ($websiteIds === [] ? [] : $this->storeManager->getStores() as $store) {
            if (in_array((int) $store->getWebsiteId(), $websiteIds, true)) {
                $storeIds[] = (int) $store->getId();
            }
        }
        return $storeIds;
    }

    private function filterGroup(string $field, mixed $value, string $condition): FilterGroup
    {
        /** @var FilterGroup $group */
        $group = $this->filterGroupBuilder->setFilters([
            $this->filterBuilder->setField($field)->setValue($value)->setConditionType($condition)->create(),
        ])->create();
        return $group;
    }

    /**
     * Collected mode: accumulate per-item projections of members and
     * dispatch exactly one batch execution.
     *
     * @param object $repository
     * @param FilterGroup[] $baseFilterGroups
     */
    private function runCollected(
        WorkflowInterface $workflow,
        object $repository,
        array $baseFilterGroups,
        SortOrder $sortOrder,
        string $watermarkField,
        ?string $previousWatermark,
        int $matchCap,
        AggregationConfig $aggregation
    ): ?string {
        $workflowId = (int) $workflow->getWorkflowId();
        $itemCap = $aggregation->getItemCap();
        $fields = $this->itemProjector->fieldsFor(
            $aggregation->getProjection(),
            $workflow->getConditionsSerialized()
        );

        $newWatermark = $previousWatermark;
        $scanned = 0;
        $memberCount = 0;
        $items = [];
        $currentPage = 1;
        $pageItems = [];

        do {
            $filterGroups = $this->pageFilterGroups($baseFilterGroups, $watermarkField, $previousWatermark);

            $criteria = $this->searchCriteriaBuilder
                ->setFilterGroups($filterGroups)
                ->setSortOrders([$sortOrder])
                ->setPageSize(self::PAGE_SIZE)
                ->setCurrentPage($currentPage)
                ->create();

            $pageItems = $repository->getList($criteria)->getItems();

            foreach ($pageItems as $entity) {
                if ($scanned >= $matchCap) {
                    break 2;
                }

                $flat = $this->toFlatArray($entity, $workflow->getEntityType());
                $entityId = $this->resolveEntityId($entity, $flat);
                if ($entityId === null) {
                    continue;
                }
                $flat['entity_id'] = $entityId;
                $scanned++;
                // Watermark advances for every scanned row (member or not) so a
                // non-matching row is never re-scanned into a later digest.
                $newWatermark = $this->advanceWatermark($newWatermark, $flat[$watermarkField] ?? null);

                // Membership enforced per item on BOTH paths: mapped criteria
                // may be approximate; the fallback path did no filtering at all.
                if (!$this->membershipEvaluator->matches($workflow, $flat)) {
                    continue;
                }
                $memberCount++;
                if (count($items) < $itemCap) {
                    $items[] = $this->itemProjector->project($flat, $fields);
                }
            }
            $this->entityCacheCleaner->clean();

            $currentPage++;
        } while (count($pageItems) === self::PAGE_SIZE && $scanned < $matchCap);

        $this->dispatchBatch(
            $workflow,
            $aggregation,
            $memberCount,
            $items,
            $itemCap,
            $previousWatermark,
            $newWatermark
        );

        return $newWatermark;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function dispatchBatch(
        WorkflowInterface $workflow,
        AggregationConfig $aggregation,
        int $memberCount,
        array $items,
        int $itemCap,
        ?string $windowFrom,
        ?string $windowTo
    ): void {
        $workflowId = (int) $workflow->getWorkflowId();

        if ($memberCount < $aggregation->getMinItems()) {
            // The next digest starts after these records, they are not counted again
            $this->logger->debug('Workflow collected digest below min_items; dropped', [
                'workflow_id' => $workflowId,
                'members' => $memberCount,
                'min_items' => $aggregation->getMinItems(),
            ]);
            return;
        }

        $context = $this->batchContextBuilder->build(
            $memberCount,
            $items,
            ['from' => $windowFrom, 'to' => $windowTo],
            $itemCap
        );

        $this->dispatcher->dispatch($workflowId, $context, WorkflowInterface::TRIGGER_TYPE_SCHEDULE);
    }

    /**
     * @return AggregationConfig|null null for a workflow that runs once per record
     */
    private function collectedConfig(WorkflowInterface $workflow): ?AggregationConfig
    {
        try {
            $config = AggregationConfig::fromJson($workflow->getAggregation());
        } catch (\InvalidArgumentException $e) {
            $this->logger->warning(sprintf(
                'QueryRunner: workflow #%d has an invalid aggregation config; running per-entity. %s',
                (int) $workflow->getWorkflowId(),
                $e->getMessage()
            ));
            return null;
        }
        return $config !== null && $config->isCollected() ? $config : null;
    }

    /**
     * @param FilterGroup[] $baseFilterGroups
     * @return FilterGroup[]
     */
    private function pageFilterGroups(array $baseFilterGroups, string $watermarkField, ?string $previousWatermark): array
    {
        $filterGroups = $baseFilterGroups;
        if ($previousWatermark !== null && $previousWatermark !== '') {
            $filterGroups[] = $this->filterGroup($watermarkField, $previousWatermark, 'gt');
        }
        return $filterGroups;
    }

    private function advanceWatermark(?string $current, mixed $candidate): ?string
    {
        if (is_string($candidate) && $candidate !== '' && ($current === null || $candidate > $current)) {
            return $candidate;
        }
        return $current;
    }

    /**
     * Converts the repository DTO to a flat snapshot array for the dispatch
     * payload, via getData() (extensible/EAV models) or __toArray() as a
     * fallback for plain data objects.
     */
    /**
     * The same shape as the data of an event, with custom attributes among the other fields
     *
     * @return array<string, mixed>
     */
    private function toFlatArray(object $entity, string $entityType): array
    {
        return $this->entityDataConverter->toFlatArray($entity, $this->dtoInterfaces[$entityType] ?? '');
    }

    /**
     * @param array<string, mixed> $flat
     */
    private function resolveEntityId(object $entity, array $flat): ?int
    {
        if (isset($flat['entity_id']) && is_numeric($flat['entity_id'])) {
            return (int) $flat['entity_id'];
        }
        if (method_exists($entity, 'getId')) {
            $id = $entity->getId();
            return $id !== null && is_numeric($id) ? (int) $id : null;
        }
        return null;
    }
}
