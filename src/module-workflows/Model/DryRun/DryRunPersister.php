<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Execution\ExecutionBuilder;
use Psr\Log\LoggerInterface;

/**
 * Keeps the result of a test as a run with the mode "dry_run", so that the page of a
 * run can show it and everybody sees who tested what. Tests of a workflow that isn't
 * saved yet are not kept. PruneExecutions deletes them soon.
 */
class DryRunPersister
{
    public const CONFIG_PERSIST = 'mageos_workflows/dry_run/persist';

    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    public function __construct(
        private readonly ExecutionBuilder $executionBuilder,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly ResourceConnection $resourceConnection,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::CONFIG_PERSIST);
    }

    /**
     * Persist a dry-run of a saved workflow. Returns the new execution id, or
     * null when persistence is disabled, the workflow is unsaved, or the write
     * failed (a failed audit write must never break the preview).
     */
    public function persist(Trace $trace, WorkflowInterface $workflow, int $entityId, int $storeId): ?int
    {
        if (!$this->isEnabled() || $workflow->getWorkflowId() === null) {
            return null;
        }

        try {
            $execution = $this->executionBuilder->build($workflow, ['entity_id' => $entityId], $entityId, $storeId);
            $execution->setStatus(WorkflowExecutionInterface::STATUS_COMPLETE);
            $execution->setMode(WorkflowExecutionInterface::MODE_DRY_RUN);
            $execution = $this->executionRepository->save($execution);

            $this->writeSteps((int) $execution->getExecutionId(), $trace);
            $this->stampCompletedAt((int) $execution->getExecutionId());

            return (int) $execution->getExecutionId();
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Could not persist dry-run audit row: %s', $e->getMessage()));
            return null;
        }
    }

    private function writeSteps(int $executionId, Trace $trace): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::STEP_TABLE);
        $now = gmdate('Y-m-d H:i:s');

        foreach ($trace->getSteps() as $step) {
            $connection->insert($table, [
                'execution_id' => $executionId,
                'step_key' => $step->getStepKey(),
                'parent_iteration' => $step->getParentIteration(),
                'iteration' => $step->getIteration(),
                'status' => $this->mapStatus($step->getStatus()),
                'result' => $this->encodeJson($step->toArray()),
                'error' => $step->getStatus() === TraceStepStatus::WOULD_FAIL ? (string) $step->getWould() : null,
                'started_at' => $now,
                'finished_at' => $now,
            ]);
        }
    }

    private function mapStatus(TraceStepStatus $status): string
    {
        return match ($status) {
            TraceStepStatus::WOULD_RUN => 'complete',
            TraceStepStatus::WOULD_FAIL => 'failed',
            TraceStepStatus::SKIPPED, TraceStepStatus::PRODUCTION_STOPS_HERE => 'skipped',
        };
    }

    private function stampCompletedAt(int $executionId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->update(
            $this->resourceConnection->getTableName(self::EXECUTION_TABLE),
            [WorkflowExecutionInterface::COMPLETED_AT => gmdate('Y-m-d H:i:s')],
            [WorkflowExecutionInterface::EXECUTION_ID . ' = ?' => $executionId]
        );
    }

    private function encodeJson(mixed $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
