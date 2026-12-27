<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Aggregation\AggregationConfig;
use MageOS\Workflows\Model\Aggregation\BatchAccumulator;
use MageOS\Workflows\Model\Execution\ExecutionBuilder;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use Psr\Log\LoggerInterface;

/**
 * Single entry point for all trigger types (docs/08-execution-model.md).
 *
 * Guards, in order: workflow status, loop depth, bulk suppression, website
 * scope, one run per chain and record, atomic debounce. Survivors get an execution row (pending, definition
 * snapshot pinned, trigger type recorded) published to the mageos.workflow.execute queue.
 */
class Dispatcher implements DispatcherInterface
{
    public const TOPIC_EXECUTE = 'mageos.workflow.execute';
    public const TOPIC_RESUME = 'mageos.workflow.resume';

    public const CONFIG_DEBOUNCE_WINDOW = 'mageos_workflows/guards/debounce_window_seconds';
    public const DEFAULT_DEBOUNCE_WINDOW = 60;

    private const DEBOUNCE_TABLE = 'mageos_workflow_debounce';
    private const PAYLOAD_PREFIX = 'data:';
    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    /**
     * Wait-resume fan-out cap per event delivery; the remainder is picked up
     * by subsequent deliveries or times out via the sweeper.
     */
    private const WAIT_RESUME_BATCH = 200;

    public function __construct(
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly ExecutionBuilder $executionBuilder,
        private readonly WorkflowSuppression $suppression,
        private readonly WebsiteScope $websiteScope,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ResourceConnection $resourceConnection,
        private readonly PublisherInterface $publisher,
        private readonly LoggerInterface $logger,
        private readonly WorkflowChain $workflowChain,
        private readonly BatchAccumulator $batchAccumulator,
        private readonly ChainGuard $chainGuard
    ) {
    }

    /**
     * @param array<string, mixed> $triggerPayload
     */
    public function dispatch(
        int $workflowId,
        array $triggerPayload,
        string $triggerType = 'event',
        int $chainDepth = 0
    ): ?WorkflowExecutionInterface {
        try {
            $workflow = $this->workflowRepository->getById($workflowId);
        } catch (NoSuchEntityException $e) {
            $this->logger->warning(sprintf('Workflow dispatch skipped: workflow %d not found', $workflowId));
            return null;
        }

        return $this->dispatchLoaded($workflow, $triggerPayload, $triggerType, $chainDepth);
    }

    /**
     * A direct source checks the destination on the same definition that will run. Do not fetch it
     * a second time: it might have been edited between checking the source and taking the snapshot.
     *
     * @param array<string, mixed> $triggerPayload
     */
    public function dispatchLoaded(
        WorkflowInterface $workflow,
        array $triggerPayload,
        string $triggerType = WorkflowInterface::TRIGGER_TYPE_EVENT,
        int $chainDepth = 0
    ): ?WorkflowExecutionInterface {
        $workflowId = (int) $workflow->getWorkflowId();
        $status = $workflow->getStatus();
        if ($status !== WorkflowInterface::STATUS_ENABLED && $status !== WorkflowInterface::STATUS_SHADOW) {
            return null;
        }

        // A chain of different workflows is fine, a workflow starting itself again is a loop
        $chain = $this->workflowChain->get();
        $ownRuns = count(array_keys($chain, $workflowId, true));
        if ($chainDepth > $workflow->getLoopGuardDepth() || $ownRuns >= max(1, $workflow->getLoopGuardDepth())) {
            $this->logger->info('loop_suppressed', [
                'workflow_id' => $workflowId,
                'chain' => $chain,
                'chain_depth' => $chainDepth,
                'loop_guard_depth' => $workflow->getLoopGuardDepth(),
            ]);
            return null;
        }

        // Batch accumulation branch, guarded on the aggregation column
        // being non-null so per-entity workflows are entirely unaffected. It
        // sits AT the suppression guard: an aggregated workflow with
        // aggregate_suppressed_events set keeps accumulating while suppression
        // drops per-entity workflows (the storm becomes one digest). The event
        // is appended to a batch instead of creating an execution — the flush
        // sweep releases one execution per window.
        $aggregation = $this->aggregationConfig($workflow);
        if ($aggregation !== null && $aggregation->isWindow()) {
            if (!$aggregation->shouldAccumulateUnderSuppression($this->suppression->isSuppressed())) {
                $this->logger->debug('Workflow batch accumulation suppressed (not opted in)', [
                    'workflow_id' => $workflowId,
                ]);
                return null;
            }
            if (!$this->matchesScope($workflow, $triggerPayload)) {
                return null;
            }
            $this->batchAccumulator->accumulate($workflow, $aggregation, $triggerPayload);
            return null;
        }

        if ($this->suppression->isSuppressed()) {
            $this->logger->debug('Workflow dispatch suppressed (bulk suppression active)', [
                'workflow_id' => $workflowId,
            ]);
            return null;
        }

        if (!$this->matchesScope($workflow, $triggerPayload)) {
            return null;
        }

        $entityId = $this->extractEntityId($triggerPayload);
        $change = $this->identifyChange($triggerPayload);
        $root = $this->workflowChain->getRoot();
        if ($root !== null && $this->chainGuard->hasRun($workflowId, $entityId, $root, $triggerPayload)) {
            $this->logger->info('loop_suppressed', [
                'workflow_id' => $workflowId,
                'entity_id' => $entityId,
                'chain' => $chain,
            ]);
            return null;
        }

        // Both or none: if a consumer is killed in between, the event comes again
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            $accepted = $this->claimChange($workflowId, $entityId, $change);
            $execution = $accepted !== null
                ? $this->save($workflow, $triggerPayload, $triggerType, $chainDepth, $root ?? $accepted)
                : null;
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        if ($execution === null) {
            $this->logger->debug('Workflow dispatch debounced', [
                'workflow_id' => $workflowId,
                'entity_id' => $entityId,
            ]);
            return null;
        }
        $this->publish(self::TOPIC_EXECUTE, (int) $execution->getExecutionId());

        return $execution;
    }

    /**
     * Start a run without any of the guards above, for runs that someone starts on purpose.
     *
     * @param array<string, mixed> $triggerPayload
     */
    public function start(
        WorkflowInterface $workflow,
        array $triggerPayload,
        string $triggerType,
        int $chainDepth = 0
    ): WorkflowExecutionInterface {
        $execution = $this->save($workflow, $triggerPayload, $triggerType, $chainDepth);
        $this->publish(self::TOPIC_EXECUTE, (int) $execution->getExecutionId());

        return $execution;
    }

    /**
     * @param array<string, mixed> $triggerPayload
     */
    private function save(
        WorkflowInterface $workflow,
        array $triggerPayload,
        string $triggerType,
        int $chainDepth,
        ?string $root = null
    ): WorkflowExecutionInterface {
        return $this->executionRepository->save($this->createExecution(
            $workflow,
            $triggerPayload,
            $triggerType,
            $this->extractEntityId($triggerPayload),
            $chainDepth,
            $root
        ));
    }

    /**
     * Go on with a run at its current step
     */
    public function resume(int $executionId): void
    {
        $this->publish(self::TOPIC_RESUME, $executionId);
    }

    /**
     * The run is stored already, so a broken queue only delays it: LostRuns sends the
     * message again. Async Events couldn't do that, its own retries need the queue, too.
     */
    private function publish(string $topic, int $executionId): void
    {
        try {
            $this->publisher->publish($topic, (string) $executionId);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Workflow execution %d starts later, the queue is down: %s', $executionId, $e->getMessage()),
                ['exception' => $e]
            );
        }
    }

    /**
     * @inheritDoc
     *
     * Race-safe: each candidate is claimed with an atomic waiting -> pending
     * UPDATE conditioned on the current status, so a concurrent timeout sweep
     * (or duplicate event delivery) claims each execution exactly once. The
     * event payload is written into the wait step row's result before the
     * resume publish so the consumer can route on_event and expose the
     * payload as the step's output.
     *
     * @param array<string, mixed> $eventPayload
     */
    public function resumeWaiting(int $workflowId, string $event, array $eventPayload): int
    {
        $entityId = $this->extractEntityId($eventPayload);
        if ($entityId <= 0 || $event === '') {
            return 0;
        }

        $connection = $this->resourceConnection->getConnection();
        $executionTable = $this->resourceConnection->getTableName(self::EXECUTION_TABLE);
        $stepTable = $this->resourceConnection->getTableName(self::STEP_TABLE);

        $select = $connection->select()
            ->from($executionTable, ['execution_id'])
            ->where('workflow_id = ?', $workflowId)
            ->where('status = ?', WorkflowExecutionInterface::STATUS_WAITING)
            ->where('waiting_event = ?', $event)
            ->where('entity_id = ?', $entityId)
            ->limit(self::WAIT_RESUME_BATCH);

        $resumed = 0;
        foreach (array_map('intval', $connection->fetchCol($select)) as $executionId) {
            $claimed = $connection->update(
                $executionTable,
                ['status' => WorkflowExecutionInterface::STATUS_PENDING, 'queued_at' => gmdate('Y-m-d H:i:s')],
                [
                    'execution_id = ?' => $executionId,
                    'status = ?' => WorkflowExecutionInterface::STATUS_WAITING,
                ]
            );
            if ($claimed !== 1) {
                continue;
            }

            $connection->update(
                $stepTable,
                [
                    'result' => json_encode(
                        ['resolution' => 'event', 'event' => $eventPayload],
                        JSON_UNESCAPED_SLASHES
                    ),
                ],
                [
                    'execution_id = ?' => $executionId,
                    'status = ?' => 'waiting',
                ]
            );

            try {
                $this->publisher->publish(self::TOPIC_RESUME, (string) $executionId);
                $resumed++;
            } catch (\Throwable $e) {
                // Roll the claim back so the timeout sweeper still owns it
                $connection->update(
                    $executionTable,
                    ['status' => WorkflowExecutionInterface::STATUS_WAITING],
                    [
                        'execution_id = ?' => $executionId,
                        'status = ?' => WorkflowExecutionInterface::STATUS_PENDING,
                    ]
                );
                $this->logger->error(sprintf(
                    'Wait resume of execution %d could not publish: %s',
                    $executionId,
                    $e->getMessage()
                ), ['exception' => $e]);
            }
        }

        if ($resumed > 0) {
            $this->logger->info('wait_resumed', [
                'workflow_id' => $workflowId,
                'event' => $event,
                'entity_id' => $entityId,
                'count' => $resumed,
            ]);
        }

        return $resumed;
    }

    /**
     * Website scope check with the store of the payload
     *
     * @param array<string, mixed> $payload
     */
    public function matchesScope(WorkflowInterface $workflow, array $payload): bool
    {
        return $this->websiteScope->contains($workflow->getWebsiteIds(), (int) ($payload['store_id'] ?? 0));
    }

    /**
     * What makes an event the same one again. Our own events have an ID, and
     * keep it however late the queue delivers them a second time. Of the others,
     * the same data within the debounce window counts as a repeat.
     *
     * For the children of a fan-out it's the event behind them, without the
     * trace ID, which is new with every delivery.
     *
     * @param array<string, mixed> $payload
     */
    private function identifyChange(array $payload): string
    {
        $event = is_array($payload['origin'] ?? null) ? $payload['origin'] : $payload;
        unset($event['trace_uuid'], $event['related'], $event['limit']);
        if (is_string($event['event_id'] ?? null) && $event['event_id'] !== '') {
            return 'event:' . hash('md5', $event['event_id']);
        }
        return self::PAYLOAD_PREFIX . hash('md5', (string) json_encode($event, JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    protected function now(): int
    {
        return time();
    }

    /**
     * Claim the change in the transaction that saves the run. Returns its chain root
     * or null for a repeated delivery. A stable event ID stays claimed until pruning.
     */
    private function claimChange(int $workflowId, int $entityId, string $change): ?string
    {
        if (str_starts_with($change, self::PAYLOAD_PREFIX)) {
            return $this->claimPayload($workflowId, $entityId, $change);
        }
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::DEBOUNCE_TABLE);

        try {
            $connection->insert($table, [
                'workflow_id' => $workflowId,
                'entity_id' => $entityId,
                'time_bucket' => $change,
                'created_at' => gmdate('Y-m-d H:i:s', $this->now()),
            ]);
        } catch (AlreadyExistsException $e) {
            return null;
        } catch (\Magento\Framework\DB\Adapter\DuplicateException $e) {
            return null;
        } catch (\Exception $e) {
            if ($this->isDuplicateKeyException($e)) {
                return null;
            }
            throw $e;
        }
        return $change;
    }

    /**
     * Without an event ID, compare the time since the last accepted copy of this payload.
     * A repeat on the other side of a minute boundary still belongs to the same window.
     */
    private function claimPayload(int $workflowId, int $entityId, string $change): ?string
    {
        $window = (int) $this->scopeConfig->getValue(self::CONFIG_DEBOUNCE_WINDOW);
        if ($window <= 0) {
            $window = self::DEFAULT_DEBOUNCE_WINDOW;
        }
        $now = $this->now();
        $cutoff = gmdate('Y-m-d H:i:s', max(1, $now - $window));
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::DEBOUNCE_TABLE);

        // Lock the unique row. A new row is immediately eligible. An existing row keeps
        // its timestamp, even when two workers deliver the same payload at once.
        $connection->insertOnDuplicate($table, [
            'workflow_id' => $workflowId,
            'entity_id' => $entityId,
            'time_bucket' => $change,
            'created_at' => $cutoff,
        ], ['time_bucket']);
        $claimed = $connection->update($table, ['created_at' => gmdate('Y-m-d H:i:s', $now)], [
            'workflow_id = ?' => $workflowId,
            'entity_id = ?' => $entityId,
            'time_bucket = ?' => $change,
            'created_at <= ?' => $cutoff,
        ]);

        // The row is reused, but the next accepted change needs its own loop guard.
        return $claimed === 1 ? intdiv($now, $window) . ':' . substr($change, strlen(self::PAYLOAD_PREFIX)) : null;
    }

    private function isDuplicateKeyException(\Exception $e): bool
    {
        do {
            if ($e instanceof \PDOException && (string) $e->getCode() === '23000') {
                return true;
            }
            if (stripos($e->getMessage(), 'Duplicate entry') !== false) {
                return true;
            }
            $e = $e->getPrevious();
        } while ($e instanceof \Exception);
        return false;
    }

    /**
     * @param array<string, mixed> $triggerPayload
     */
    private function createExecution(
        WorkflowInterface $workflow,
        array $triggerPayload,
        string $triggerType,
        int $entityId,
        int $chainDepth,
        ?string $root
    ): WorkflowExecutionInterface {
        $execution = $this->executionBuilder->build(
            $workflow,
            $triggerPayload,
            $entityId,
            (int) ($triggerPayload['store_id'] ?? 0),
            $this->workflowChain->get(),
            $root
        );
        $execution->setTriggerType($triggerType);
        $execution->setChainDepth(max($chainDepth, $execution->getChainDepth()));

        // The event that started this run and others for related records, for the list of runs
        $originUuid = $triggerPayload['origin']['trace_uuid'] ?? null;
        if (is_string($originUuid) && $originUuid !== '') {
            $execution->setOriginUuid($originUuid);
        }

        return $execution;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractEntityId(array $payload): int
    {
        return (int) ($payload['entity_id'] ?? $payload['id'] ?? 0);
    }

    /**
     * The workflow's aggregation config, or null for a per-entity workflow (or
     * an unparseable config, which is logged and treated as per-entity so a
     * bad column never silently swallows every event).
     */
    private function aggregationConfig(WorkflowInterface $workflow): ?AggregationConfig
    {
        try {
            return AggregationConfig::fromJson($workflow->getAggregation());
        } catch (\InvalidArgumentException $e) {
            $this->logger->error(sprintf(
                'Workflow %d has an invalid aggregation config; dispatching per-entity. %s',
                (int) $workflow->getWorkflowId(),
                $e->getMessage()
            ));
            return null;
        }
    }
}
