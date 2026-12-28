<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowExecutionStepsProviderInterface;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsAdminUi\Model\Execution\StepDescriber;

/**
 * What the picture of a run shows: the state of every step, and next to it what conditions
 * found, what was decided and which attempts failed.
 */
class RunPath
{
    public function __construct(
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly WorkflowExecutionStepsProviderInterface $stepsProvider,
        private readonly ResourceConnection $resourceConnection,
        private readonly StepDescriber $stepDescriber,
        private readonly RunHistory $history,
        private readonly RunAccess $runAccess,
        private readonly RunSummary $summary
    ) {
    }

    /**
     * Times are ISO 8601 in UTC. "conditions" are those of the start, "checks" those of a step.
     * "edge_taken" names the path a step took, also when no step comes after it: "result" says why
     * the run ended there.
     *
     * @return array{status: string, waiting_for: ?string, result: array{level: string, text: string}|null,
     *     conditions: array<int, array<string, mixed>>, steps: array<int, array<string, mixed>>}
     * @throws NoSuchEntityException
     */
    public function get(int $executionId): array
    {
        /** @var WorkflowExecution $execution */
        $execution = $this->executionRepository->getById($executionId);
        $mayRead = $this->runAccess->isAllowed($execution);
        $details = $mayRead ? $this->describeSteps($executionId, $execution->getDefinitionSnapshot()) : [];
        $steps = [];
        foreach ($this->stepsProvider->getSteps($executionId) as $step) {
            $isItem = $step->getIteration() !== null;
            $steps[] = [
                'step_key' => $step->getStepKey(),
                'status' => $step->getStatus(),
                'started_at' => self::isoDate($step->getStartedAt()),
                'finished_at' => self::isoDate($step->getFinishedAt()),
                'edge_taken' => $step->getEdgeTaken(),
                'error_summary' => $step->getErrorSummary(),
            ] + ($isItem ? [] : $details[$step->getStepKey()] ?? []);
        }
        $conditions = json_decode((string) $execution->getData('condition_checks'), true);

        return [
            'status' => $execution->getStatus(),
            'waiting_for' => $execution->getWaitingFor(),
            'result' => $this->summary->get([$executionId])[$executionId] ?? null,
            'conditions' => $mayRead && is_array($conditions) ? $conditions : [],
            'steps' => $steps,
        ];
    }

    /**
     * @return array<string, array<string, mixed>> by step, without the items of loops
     */
    private function describeSteps(int $executionId, string $definition): array
    {
        $steps = (array) (json_decode($definition, true)['steps'] ?? []);
        $attempts = $this->history->getAttempts($executionId);
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName('mageos_workflow_execution_step'))
                ->where('execution_id = ?', $executionId)
                ->where('iteration IS NULL')
        );
        $details = [];
        foreach ($rows as $row) {
            $stepKey = (string) $row['step_key'];
            $described = $this->stepDescriber->describe($row, (array) ($steps[$stepKey] ?? []));
            $details[$stepKey] = [
                'resume_at' => $row['status'] === 'waiting' ? self::isoDate($row['resume_at']) : null,
                'note' => $described['note'],
                'checks' => $described['checks'],
                'attempts' => array_map(fn (array $attempt): array => [
                    'at' => self::isoDate($attempt['at']),
                    'error' => $this->stepDescriber->redact($attempt['error']),
                    'continued_by' => $attempt['continued_by'],
                    'continued_at' => self::isoDate($attempt['continued_at']),
                ], $attempts[$stepKey] ?? []),
            ];
        }
        return $details;
    }

    private static function isoDate(?string $utc): ?string
    {
        return $utc === null ? null : WorkflowLifecycle::isoDate($utc);
    }
}
