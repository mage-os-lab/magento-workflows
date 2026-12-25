<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Model\Secrets\SecretMask;
use Psr\Log\LoggerInterface;

/**
 * Stores how far a run came, and ends it: done, skipped or failed, with everything that follows from it.
 */
class RunState
{
    private const EXECUTION_TABLE = 'mageos_workflow_execution';

    public function __construct(
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly ResourceConnection $resourceConnection,
        private readonly CircuitBreaker $circuitBreaker,
        private readonly ManagerInterface $eventManager,
        private readonly RunHistory $history,
        private readonly SecretMask $secretMask,
        private readonly LoggerInterface $logger,
        private readonly ?ApprovalTaskManagerInterface $approvalTaskManager = null
    ) {
    }

    /**
     * @param ExecutionContext|null $ctx null when what the steps returned stays as it was stored
     * @return bool false when someone cancelled the run in the meantime
     */
    public function save(WorkflowExecutionInterface $execution, ?ExecutionContext $ctx = null): bool
    {
        if ($ctx !== null) {
            $this->storeContext($execution, $ctx);
        }
        $this->executionRepository->save($execution);

        return $execution->getStatus() !== WorkflowExecutionInterface::STATUS_CANCELLED;
    }

    /**
     * End a run that had nothing to do for its record
     */
    public function skip(WorkflowExecutionInterface $execution, ExecutionContext $ctx): void
    {
        $execution->setStatus(WorkflowExecutionInterface::STATUS_SKIPPED);
        $this->save($execution, $ctx);
        $this->markCompletedAt($execution);
    }

    /**
     * For a run that turned out to be one too many
     */
    public function delete(WorkflowExecutionInterface $execution): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName(self::EXECUTION_TABLE),
            ['execution_id = ?' => (int) $execution->getExecutionId()]
        );
    }

    /**
     * What the conditions of the workflow found, for the page of the run
     *
     * @param array<int, array<string, mixed>> $checks
     */
    public function saveChecks(WorkflowExecutionInterface $execution, array $checks): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::EXECUTION_TABLE),
            ['condition_checks' => StepRows::encode($checks)],
            ['execution_id = ?' => (int) $execution->getExecutionId()]
        );
    }

    public function complete(WorkflowExecutionInterface $execution, ?ExecutionContext $ctx = null): void
    {
        $execution->setStatus(WorkflowExecutionInterface::STATUS_COMPLETE);
        $execution->setCurrentStep(null);
        if (!$this->save($execution, $ctx)) {
            return;
        }
        $this->markCompletedAt($execution);
        $this->countForCircuitBreaker($execution, $ctx);
        $this->eventManager->dispatch('workflow_execution_complete', ['execution' => $execution]);
    }

    /**
     * @param bool $onPurpose the workflow itself ended the run as failed, that is no problem of the workflow
     */
    public function fail(
        WorkflowExecutionInterface $execution,
        ?string $stepKey,
        string $error,
        ?ExecutionContext $ctx = null,
        bool $logError = true,
        bool $onPurpose = false
    ): void {
        $error = $this->secretMask->hide($error);
        if ($logError) {
            $this->logger->error(sprintf(
                'Workflow execution %d failed%s: %s',
                (int) $execution->getExecutionId(),
                $stepKey !== null ? sprintf(' at step "%s"', $stepKey) : '',
                $error
            ));
        }
        $execution->setStatus(WorkflowExecutionInterface::STATUS_FAILED);
        if (!$this->save($execution, $ctx)) {
            return;
        }
        $this->markCompletedAt($execution);
        $this->history->add([(int) $execution->getExecutionId()], RunHistory::FAILED, null, $stepKey, $error);
        if (!$onPurpose) {
            $this->circuitBreaker->recordFailure($execution, $error, $stepKey);
        }
        $this->eventManager->dispatch('workflow_execution_failed', [
            'execution' => $execution,
            'error' => $error,
            'step_key' => $stepKey,
        ]);

        // Nobody has to decide any more. A problem here must not hide the original one.
        if ($this->approvalTaskManager !== null) {
            try {
                $this->approvalTaskManager->orphanTasks((int) $execution->getExecutionId());
            } catch (\Throwable $e) {
                $this->logger->error(sprintf(
                    'Orphaning approval tasks for failed execution %d itself failed: %s',
                    (int) $execution->getExecutionId(),
                    $e->getMessage()
                ));
            }
        }
    }

    /**
     * @param array<string, mixed> $output what a loop returned
     */
    public static function describeFailedItems(array $output): string
    {
        return (string) __(
            '%1 of %2 items failed. The first one: %3',
            $output['failed'],
            $output['count'],
            $output['errors'][0]['error'] ?? ''
        );
    }

    /**
     * A run also counts as failed when no item of a loop worked
     */
    private function countForCircuitBreaker(WorkflowExecutionInterface $execution, ?ExecutionContext $ctx): void
    {
        foreach ($ctx?->getSteps() ?? [] as $output) {
            if (isset($output['count'], $output['errors']) && ($output['succeeded'] ?? null) === 0
                && $output['errors'] !== []
            ) {
                $this->circuitBreaker->recordFailure(
                    $execution,
                    self::describeFailedItems($output),
                    $output['errors'][0]['step'] ?? null
                );
                return;
            }
        }
        $this->circuitBreaker->recordSuccess($execution->getWorkflowId());
    }

    private function storeContext(WorkflowExecutionInterface $execution, ExecutionContext $ctx): void
    {
        $data = $ctx->toArray();
        // Preserve {} (not []) for empty maps so the JSON shape stays stable
        foreach (['trigger', 'steps', 'workflow'] as $key) {
            if ($data[$key] === []) {
                $data[$key] = new \stdClass();
            }
        }
        $execution->setContext(StepRows::encode($data));
    }

    /**
     * completed_at is not on the data interface; stamp it directly
     */
    private function markCompletedAt(WorkflowExecutionInterface $execution): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->update(
            $this->resourceConnection->getTableName(self::EXECUTION_TABLE),
            [WorkflowExecutionInterface::COMPLETED_AT => StepRows::now()],
            [WorkflowExecutionInterface::EXECUTION_ID . ' = ?' => (int) $execution->getExecutionId()]
        );
    }
}
