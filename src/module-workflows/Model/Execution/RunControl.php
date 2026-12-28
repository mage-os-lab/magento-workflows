<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use Psr\Log\LoggerInterface;

/**
 * What a user can do with runs: start, continue, start over and cancel them.
 */
class RunControl
{
    public const OPEN_STATUSES = [
        WorkflowExecutionInterface::STATUS_PENDING,
        WorkflowExecutionInterface::STATUS_RUNNING,
        WorkflowExecutionInterface::STATUS_WAITING,
    ];
    public const RETRY_STATUSES = [
        WorkflowExecutionInterface::STATUS_FAILED,
        WorkflowExecutionInterface::STATUS_CANCELLED,
    ];

    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';
    private const CANCEL_BATCH = 1000;

    /** How many runs one click tries again */
    private const MAX_CONTINUED = 1000;
    /** Older ones are history: nobody expects their emails any more */
    private const CONTINUE_FAILED_DAYS = 7;

    public function __construct(
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly Dispatcher $dispatcher,
        private readonly ResourceConnection $resourceConnection,
        private readonly Author $author,
        private readonly HydrationProviderInterface $hydrationProvider,
        private readonly LoggerInterface $logger,
        private readonly LockManagerInterface $lockManager,
        private readonly RunHistory $history,
        private readonly PauseSwitch $pauseSwitch,
        private readonly RecordAccess $recordAccess,
        private readonly TriggerPayload $triggerPayload,
        private readonly ?ApprovalTaskManagerInterface $approvalTaskManager = null
    ) {
    }

    /**
     * Run a workflow for a record that someone picked, or once if it needs none.
     *
     * @param array<string, mixed> $eventValues what the event would add, such as the stars of a review. They aren't
     *     checked, so they must not come from a request
     * @return int execution ID
     * @throws LocalizedException
     */
    public function start(int $workflowId, ?int $entityId, array $eventValues = []): int
    {
        $workflow = $this->workflowRepository->getById($workflowId);
        $this->recordAccess->assertAllowed($workflow->getEntityType());
        $this->assertOn($workflow);
        if ($workflow->getEntityType() === WorkflowInterface::ENTITY_TYPE_NONE) {
            return $this->startAsUser($workflow, [], WorkflowInterface::TRIGGER_TYPE_MANUAL);
        }
        if ($entityId === null) {
            throw new LocalizedException(__('Choose what the workflow should run for.'));
        }
        $record = $this->hydrationProvider->getEntity($workflow->getEntityType(), $entityId);
        if ($record === null) {
            throw new LocalizedException(__('Record %1 doesn\'t exist.', $entityId));
        }

        // Mails and waiting times depend on the store
        $storeId = (int) $record->getData('store_id');
        $trigger = ['entity_id' => $entityId] + ($storeId > 0 ? ['store_id' => $storeId] : []) + $eventValues;
        if (!$this->dispatcher->matchesScope($workflow, $trigger)) {
            throw new LocalizedException(
                __('"%1" doesn\'t run for the website of record %2.', $workflow->getName(), $entityId)
            );
        }
        return $this->startAsUser($workflow, $trigger, WorkflowInterface::TRIGGER_TYPE_MANUAL);
    }

    /**
     * Start a workflow for several records. One that can't start doesn't stop the others.
     *
     * @param int[] $entityIds
     * @return array{started: int, refused: string[]} the reasons, each one once
     */
    public function startForAll(int $workflowId, array $entityIds): array
    {
        $started = [];
        $refused = [];
        try {
            foreach ($entityIds as $entityId) {
                try {
                    $this->start($workflowId, $entityId);
                    $started[] = $entityId;
                } catch (LocalizedException $e) {
                    $refused[$e->getMessage()] = $e->getMessage();
                }
            }
        } finally {
            $this->logger->info(sprintf(
                'Workflow %d started by %s for %d of %d selected records: %s',
                $workflowId,
                $this->author->getName(),
                count($started),
                count($entityIds),
                implode(', ', $started) ?: 'none'
            ));
        }
        return ['started' => count($started), 'refused' => array_values($refused)];
    }

    /**
     * Go on right now with a run that failed, was cancelled or waits after an error: at the step where it stopped,
     * with the live version of the workflow. Steps that worked aren't repeated.
     *
     * @return bool false when it goes on already
     * @throws LocalizedException
     */
    public function continue(int $executionId): bool
    {
        $execution = $this->executionRepository->getById($executionId);
        if (in_array($execution->getStatus(), [
            WorkflowExecutionInterface::STATUS_PENDING,
            WorkflowExecutionInterface::STATUS_RUNNING,
        ], true)) {
            return false; // the second click, or someone else was faster
        }
        $waitsAfterError = self::waitsAfterError($execution);
        $workflow = $this->loadForRepeat($execution, $waitsAfterError);
        if ($this->getNextStep($execution) === null) {
            throw new LocalizedException($waitsAfterError
                ? __('The step where this run stopped is no longer in the workflow. Cancel the run, then start it over.')
                : __(
                    'This run can\'t go on where it stopped, because the workflow has changed. Start it over instead.'
                ));
        }

        $connection = $this->resourceConnection->getConnection();
        $claimed = $connection->update(
            $this->getExecutionTable(),
            [
                'status' => WorkflowExecutionInterface::STATUS_PENDING,
                'queued_at' => gmdate('Y-m-d H:i:s'),
                'completed_at' => null,
                'waiting_for' => null,
                'workflow_version' => $workflow->getVersion(),
                'definition_snapshot' => $workflow->getDefinition(),
            ],
            ['execution_id = ?' => $executionId, 'status = ?' => $execution->getStatus()]
        );
        if ($claimed !== 1) {
            return false; // someone else was faster
        }
        // Temporary failures get all their attempts again
        $connection->update(
            $this->resourceConnection->getTableName(self::STEP_TABLE),
            ['attempts' => 0],
            ['execution_id = ?' => $executionId, 'step_key = ?' => $execution->getCurrentStep()]
        );
        $this->history->add(
            [$executionId],
            RunHistory::CONTINUED,
            $this->author->getName(),
            $execution->getCurrentStep()
        );
        $this->dispatcher->resume($executionId);
        $this->logger->info(sprintf('Workflow run %d continued by %s', $executionId, $this->author->getName()));
        return true;
    }

    /**
     * Go on right now with all runs of a workflow that wait after an error, and with those that failed in the
     * last seven days if asked. For after the cause was fixed.
     *
     * @return array{started: int, refused: string[], isLimited: bool} the reasons, each one once
     */
    public function continueAll(int $workflowId, bool $withFailed = false): array
    {
        $executionIds = $this->resourceConnection->getConnection()->fetchCol(
            $this->selectStopped($workflowId, $withFailed)
                ->columns('run.execution_id')
                ->order('run.execution_id')
                ->limit(self::MAX_CONTINUED)
        );
        $started = 0;
        $refused = [];
        foreach ($executionIds as $executionId) {
            try {
                $started += (int) $this->continue((int) $executionId);
            } catch (LocalizedException $e) {
                $refused[$e->getMessage()] = $e->getMessage();
            }
        }
        return [
            'started' => $started,
            'refused' => array_values($refused),
            'isLimited' => count($executionIds) === self::MAX_CONTINUED,
        ];
    }

    public static function waitsAfterError(WorkflowExecutionInterface $execution): bool
    {
        return $execution->getWaitingFor() === WorkflowExecutionInterface::WAITING_FOR_RETRY;
    }

    /**
     * The step a stopped run would go on with; null when only starting over is possible
     *
     * @return array{step: array<string, mixed>, title: string}|null
     */
    public function getNextStep(WorkflowExecutionInterface $execution): ?array
    {
        $key = (string) $execution->getCurrentStep();
        if ($key === ''
            || !(self::waitsAfterError($execution) || in_array($execution->getStatus(), self::RETRY_STATUSES, true))
        ) {
            return null;
        }
        try {
            $definition = Definition::fromJson(
                $this->workflowRepository->getById($execution->getWorkflowId())->getDefinition()
            );
        } catch (NoSuchEntityException | \InvalidArgumentException) {
            return null;
        }
        if (!$definition->hasStep($key)) {
            return null;
        }
        return ['step' => $definition->getStep($key), 'title' => $definition->getStepTitle($key)];
    }

    /**
     * Run the live version of the workflow again from its first step, with the event of the original run and the
     * record as it is now.
     *
     * @return int ID of the new execution
     * @throws LocalizedException
     */
    public function retry(int $executionId): int
    {
        // Two clicks at the same time must not send the same email twice
        $lock = 'mageos_workflow_retry_' . $executionId;
        if (!$this->lockManager->lock($lock, 10)) {
            throw new LocalizedException(__('This run was already started over.'));
        }
        try {
            return $this->startRetry($executionId);
        } finally {
            $this->lockManager->unlock($lock);
        }
    }

    /**
     * @throws LocalizedException
     */
    private function startRetry(int $executionId): int
    {
        $execution = $this->executionRepository->getById($executionId);
        $workflow = $this->loadForRepeat($execution);
        $context = (array) json_decode((string) $execution->getContext(), true);
        $trigger = (array) ($context['trigger'] ?? []);
        $entityId = $execution->getEntityId();
        if ($entityId > 0) {
            $trigger['entity_id'] = $entityId;
        }
        if ($this->triggerPayload->isRecordGone($workflow->getEntityType(), $entityId, $trigger)) {
            throw new LocalizedException(__('The record of this run was deleted, so the run can\'t run again.'));
        }
        $trigger = $this->triggerPayload->refresh(
            $workflow->getEntityType(),
            $entityId,
            $trigger,
            $workflow->getTriggerRef(),
            $context['workflow']['event_fields'] ?? null
        );

        return $this->startAsUser(
            $workflow,
            $trigger,
            $execution->getTriggerType() ?: WorkflowInterface::TRIGGER_TYPE_EVENT,
            $executionId
        );
    }

    /**
     * @throws LocalizedException
     */
    private function loadForRepeat(
        WorkflowExecutionInterface $execution,
        bool $waitsAfterError = false
    ): WorkflowInterface {
        if ($execution->getMode() !== WorkflowExecutionInterface::MODE_LIVE
            || !($waitsAfterError || in_array($execution->getStatus(), self::RETRY_STATUSES, true))
        ) {
            throw new LocalizedException(__('Only failed and canceled runs can run again.'));
        }
        if ($this->findRetry((int) $execution->getExecutionId()) !== null) {
            throw new LocalizedException(__('This run was already started over.'));
        }
        try {
            $workflow = $this->workflowRepository->getById($execution->getWorkflowId());
        } catch (NoSuchEntityException) {
            throw new LocalizedException(__('This workflow was deleted, so the run can\'t run again.'));
        }
        if (!$waitsAfterError) {
            $this->assertOn($workflow); // that one would go on by itself anyway
        }

        $context = (array) json_decode((string) $execution->getContext(), true);
        if (($context['workflow']['entity_type'] ?? null) !== $workflow->getEntityType()) {
            throw new LocalizedException(
                __('This workflow now works with another kind of record, so the run can\'t run again.')
            );
        }
        // As for starting the workflow for this record by hand
        $this->recordAccess->assertAllowed($workflow->getEntityType());

        return $workflow;
    }

    /**
     * The run that repeats this one, unless that failed as well
     */
    public function findRetry(int $executionId): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        $retryId = $connection->fetchOne(
            $connection->select()
                ->from($this->getExecutionTable(), 'execution_id')
                ->where('retry_of = ?', $executionId)
                ->where('status NOT IN (?)', self::RETRY_STATUSES)
                ->order('execution_id DESC')
                ->limit(1)
        );
        return $retryId ? (int) $retryId : null;
    }

    /**
     * Stop a run before its next step. A step that is running right now still finishes.
     *
     * @return bool false when the run was over already
     */
    public function cancel(int $executionId): bool
    {
        return $this->cancelMany([$executionId]) === 1;
    }

    /**
     * @param int|null $workflowId null for the runs of all workflows
     * @param string|null $reason for the history of the runs
     * @param int|null $beforeVersion only runs with an older version of the workflow
     * @return int number of cancelled runs
     */
    public function cancelAll(?int $workflowId, ?string $reason = null, ?int $beforeVersion = null): int
    {
        $select = $this->selectOpen($workflowId, 'execution_id');
        if ($beforeVersion !== null) {
            $select->where('workflow_version < ?', $beforeVersion);
        }
        // Deleting a workflow ends its runs in one transaction, see ResourceModel\Workflow::lock()
        $select->forUpdate();
        return $this->cancelMany($this->resourceConnection->getConnection()->fetchCol($select), $reason);
    }

    /**
     * The run read by the consumer before taking the workflow lock may have
     * been cancelled while the worker waited for a concurrent publication.
     */
    public function lockClaimedDelay(int $workflowId, int $executionId): bool
    {
        $connection = $this->resourceConnection->getConnection();
        return (bool) $connection->fetchOne(
            $connection->select()->from($this->getExecutionTable(), 'execution_id')
                ->where('execution_id = ?', $executionId)
                ->where('workflow_id = ?', $workflowId)
                ->where('waiting_for = ?', WorkflowExecutionInterface::WAITING_FOR_PUBLISHED)
                ->where('status = ?', WorkflowExecutionInterface::STATUS_PENDING)
                ->forUpdate()
        );
    }

    /**
     * Called with the workflow locked. A claimed delay is already pending but
     * keeps its marker until the resume consumer commits its choice of steps.
     */
    public function cancelFollowingDelays(int $workflowId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $after = 0;
        do {
            $ids = $connection->fetchCol(
                $this->selectOpen($workflowId, 'execution_id')
                    ->where('waiting_for = ?', WorkflowExecutionInterface::WAITING_FOR_PUBLISHED)
                    ->where('execution_id > ?', $after)
                    ->order('execution_id ASC')
                    ->limit(self::CANCEL_BATCH)
                    ->forUpdate()
            );
            if ($ids !== []) {
                $this->cancelMany($ids, (string) __('The workflow was turned off or its running mode changed.'));
                $after = (int) end($ids);
            }
        } while (count($ids) === self::CANCEL_BATCH);
    }

    /**
     * A workflow that waits for weeks can have thousands of open runs, so they end in batches.
     *
     * @param array<int, int|string> $executionIds
     * @param string|null $reason for the history of the runs
     * @return int number of cancelled runs, without those that were over already
     */
    public function cancelMany(array $executionIds, ?string $reason = null): int
    {
        $cancelled = 0;
        foreach (array_chunk(array_map('intval', $executionIds), self::CANCEL_BATCH) as $batch) {
            $cancelled += $this->cancelBatch($batch, $reason);
        }
        return $cancelled;
    }

    /**
     * @param int[] $executionIds
     */
    private function cancelBatch(array $executionIds, ?string $reason): int
    {
        $connection = $this->resourceConnection->getConnection();
        $now = gmdate('Y-m-d H:i:s');
        $connection->beginTransaction();
        try {
            $hasApproval = $connection->fetchPairs(
                $connection->select()
                    ->from($this->getExecutionTable(), [
                        'execution_id',
                        new Expression('definition_snapshot LIKE \'%"approval"%\''),
                    ])
                    ->where('execution_id IN (?)', $executionIds)
                    ->where('status IN (?)', self::OPEN_STATUSES)
                    ->forUpdate()
            );
            $openIds = array_keys($hasApproval);
            if ($openIds !== []) {
                $connection->update(
                    $this->getExecutionTable(),
                    [
                        'status' => WorkflowExecutionInterface::STATUS_CANCELLED,
                        'waiting_event' => null,
                        'waiting_for' => null,
                        'completed_at' => $now,
                    ],
                    ['execution_id IN (?)' => $openIds]
                );
                $connection->update(
                    $this->resourceConnection->getTableName(self::STEP_TABLE),
                    ['status' => WorkflowExecutionStepInterface::STATUS_SKIPPED, 'finished_at' => $now],
                    [
                        'execution_id IN (?)' => $openIds,
                        'status IN (?)' => [
                            WorkflowExecutionStepInterface::STATUS_PENDING,
                            WorkflowExecutionStepInterface::STATUS_WAITING,
                        ],
                    ]
                );
                $this->history->add($openIds, RunHistory::CANCELLED, $this->author->getName(), null, $reason);
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        foreach (array_keys(array_filter($hasApproval)) as $executionId) {
            $this->closeApprovals($executionId);
        }
        return count($openIds);
    }

    private function closeApprovals(int $executionId): void
    {
        try {
            $this->approvalTaskManager?->orphanTasks($executionId);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Could not close the approvals of cancelled execution %d: %s', $executionId, $e->getMessage()),
                ['exception' => $e]
            );
        }
    }

    /**
     * Runs that aren't over: "retrying" wait for the next attempt after an error, "going" are all others.
     *
     * @param int|null $workflowId null for the runs of all workflows
     * @return array{going: int, retrying: int}
     */
    public function countOpen(?int $workflowId = null): array
    {
        $counts = $this->openCounts($workflowId);
        // Callers sum the two disjoint counts. "following" is a subset of "going".
        return ['going' => $counts['going'], 'retrying' => $counts['retrying']];
    }

    /** @return array{going: int, retrying: int, following?: int} */
    private function openCounts(?int $workflowId): array
    {
        $isFollowing = "waiting_for = '" . WorkflowExecutionInterface::WAITING_FOR_PUBLISHED . "'";
        $isRetrying = 'status = \'waiting\' AND waiting_for = \'retry\'';
        $counts = $this->resourceConnection->getConnection()->fetchRow($this->selectOpen($workflowId, [
            'following' => new Expression('COUNT(CASE WHEN ' . $isFollowing . ' THEN 1 END)'),
            'open' => new Expression('COUNT(*)'),
            'retrying' => new Expression('COUNT(CASE WHEN ' . $isRetrying . ' THEN 1 END)'),
        ]));
        $retrying = (int) ($counts['retrying'] ?? 0);

        $open = ['going' => (int) ($counts['open'] ?? 0) - $retrying, 'retrying' => $retrying];
        if (!empty($counts['following'])) {
            $open['following'] = (int) $counts['following'];
        }
        return $open;
    }

    /**
     * What happens to the runs of a workflow after a change: see countOpen(), and "failed" are those of the last
     * seven days that nobody started over
     *
     * @return array{going: int, retrying: int, failed: int, following?: int}
     */
    public function countUnfinished(int $workflowId): array
    {
        $open = $this->openCounts($workflowId);
        $stopped = (int) $this->resourceConnection->getConnection()->fetchOne(
            $this->selectStopped($workflowId, true)->columns(new Expression('COUNT(*)'))
        );
        return $open + ['failed' => max(0, $stopped - $open['retrying'])];
    }

    /**
     * Runs that wait after an error, and those that failed lately if asked
     *
     * @return Select
     */
    private function selectStopped(int $workflowId, bool $withFailed)
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->getExecutionTable();
        $select = $connection->select()
            ->from(['run' => $table], [])
            ->where('run.workflow_id = ?', $workflowId)
            ->where('run.mode = ?', WorkflowExecutionInterface::MODE_LIVE);
        $waiting = $connection->quoteInto('(run.status = ?', WorkflowExecutionInterface::STATUS_WAITING)
            . $connection->quoteInto(' AND run.waiting_for = ?)', WorkflowExecutionInterface::WAITING_FOR_RETRY);
        if (!$withFailed) {
            return $select->where($waiting);
        }
        $since = gmdate('Y-m-d H:i:s', time() - self::CONTINUE_FAILED_DAYS * 86400);
        $repeated = $connection->select()
            ->from(['again' => $table], [new Expression('1')])
            ->where('again.retry_of = run.execution_id')
            ->where('again.status NOT IN (?)', self::RETRY_STATUSES);

        return $select
            ->where($waiting . $connection->quoteInto(
                ' OR (run.status = ?',
                WorkflowExecutionInterface::STATUS_FAILED
            ) . $connection->quoteInto(' AND run.triggered_at >= ?', $since) . ' AND NOT EXISTS (' . $repeated . '))');
    }

    /**
     * @param array<string, mixed> $trigger
     */
    private function startAsUser(
        WorkflowInterface $workflow,
        array $trigger,
        string $triggerType,
        ?int $retryOf = null
    ): int {
        $executionId = (int) $this->dispatcher->start($workflow, $trigger, $triggerType)->getExecutionId();
        $this->resourceConnection->getConnection()->update(
            $this->getExecutionTable(),
            ['retry_of' => $retryOf, 'started_by' => $this->author->getName()],
            ['execution_id = ?' => $executionId]
        );
        return $executionId;
    }

    /**
     * @throws LocalizedException
     */
    private function assertOn(WorkflowInterface $workflow): void
    {
        if ($this->pauseSwitch->isPaused()) {
            throw new LocalizedException(
                __('All workflows are paused. Start them again on the page of the workflows first.')
            );
        }
        if (!in_array(
            $workflow->getStatus(),
            [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW],
            true
        )) {
            throw new LocalizedException(__('"%1" is off. Turn it on first.', $workflow->getName()));
        }
    }

    /**
     * @param string|array<string, \Zend_Db_Expr> $columns
     * @return Select
     */
    private function selectOpen(?int $workflowId, $columns)
    {
        $select = $this->resourceConnection->getConnection()->select()
            ->from($this->getExecutionTable(), $columns)
            ->where('status IN (?)', self::OPEN_STATUSES);

        return $workflowId === null ? $select : $select->where('workflow_id = ?', $workflowId);
    }

    private function getExecutionTable(): string
    {
        return $this->resourceConnection->getTableName(self::EXECUTION_TABLE);
    }
}
