<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Model\Execution\ShortResult;
use MageOS\Workflows\Model\Secrets\SecretMask;
use Psr\Log\LoggerInterface;

/**
 * What happened to every step of a run, and in a loop to every step of every item.
 *
 * The rows are written before and after each side effect, so a run that was interrupted knows how far it came.
 */
class StepRows
{
    /** The page of a run lists this many items of a loop, plus the ones that failed */
    public const LOOP_ITEMS_SHOWN = 100;

    private const TABLE = 'mageos_workflow_execution_step';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly SecretMask $secretMask,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Insert or update the row of a step
     *
     * @param array<string, mixed> $data
     * @param int|null $iteration item of a loop, from 0
     */
    public function save(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        array $data,
        ?int $iteration = null,
        ?int $parent = null
    ): void {
        if (isset($data['error'])) {
            $data['error'] = $this->secretMask->hide($data['error']);
        }
        $connection = $this->resourceConnection->getConnection();
        $table = $this->getTable();

        $select = $connection->select()
            ->from($table, [WorkflowExecutionStepInterface::STEP_EXECUTION_ID])
            ->where('execution_id = ?', (int) $execution->getExecutionId())
            ->where('step_key = ?', $stepKey)
            ->where($parent === null ? 'parent_iteration IS NULL' : 'parent_iteration = ?', $parent)
            ->where($iteration === null ? 'iteration IS NULL' : 'iteration = ?', $iteration)
            ->limit(1);
        $stepExecutionId = $connection->fetchOne($select);

        if ($stepExecutionId) {
            $connection->update(
                $table,
                $data,
                [WorkflowExecutionStepInterface::STEP_EXECUTION_ID . ' = ?' => (int) $stepExecutionId]
            );
        } else {
            $connection->insert($table, array_merge([
                'execution_id' => (int) $execution->getExecutionId(),
                'step_key' => $stepKey,
                'parent_iteration' => $parent,
                'iteration' => $iteration,
                'status' => WorkflowExecutionStepInterface::STATUS_PENDING,
            ], $data));
        }
    }

    /**
     * @param array<string, mixed> $output
     */
    public function fail(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        string $error,
        array $output = [],
        ?int $iteration = null,
        ?int $parent = null
    ): void {
        $this->logger->error(sprintf(
            'Workflow execution %d step "%s" failed: %s',
            (int) $execution->getExecutionId(),
            $stepKey,
            $error
        ));
        $this->save($execution, $stepKey, [
            'status' => WorkflowExecutionStepInterface::STATUS_FAILED,
            'error' => $error,
            'result' => $output !== []
                ? self::encode(['status' => ActionResultInterface::STATUS_FAILURE, 'output' => $output])
                : null,
            'finished_at' => self::now(),
        ], $iteration, $parent);
    }

    /**
     * Keep the original start across automatic retries. Continuing a stopped run by hand resets attempts to zero.
     */
    public function retryStart(WorkflowExecutionInterface $execution, string $stepKey): string
    {
        $connection = $this->resourceConnection->getConnection();
        $started = $connection->fetchOne(
            $connection->select()
                ->from($this->getTable(), ['started_at'])
                ->where('execution_id = ?', (int) $execution->getExecutionId())
                ->where('step_key = ?', $stepKey)
                ->where('iteration IS NULL')
                ->where('attempts > 0')
                ->limit(1)
        );
        return $started ?: self::now();
    }

    public function exist(int $executionId): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->getTable(), ['step_execution_id'])
                ->where('execution_id = ?', $executionId)
                ->limit(1)
        );
    }

    /**
     * Of a run that was cancelled
     */
    public function closeOpen(WorkflowExecutionInterface $execution): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->getTable(),
            ['status' => WorkflowExecutionStepInterface::STATUS_SKIPPED, 'finished_at' => self::now()],
            [
                'execution_id = ?' => (int) $execution->getExecutionId(),
                'status IN (?)' => [
                    WorkflowExecutionStepInterface::STATUS_PENDING,
                    WorkflowExecutionStepInterface::STATUS_RUNNING,
                    WorkflowExecutionStepInterface::STATUS_WAITING,
                ],
            ]
        );
    }

    /**
     * The item a loop was at, null before the first one
     *
     * @param string[] $loopSteps
     */
    public function findLastItem(WorkflowExecutionInterface $execution, array $loopSteps, ?int $parent = null): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        $last = $connection->fetchOne(
            $connection->select()
                ->from($this->getTable(), ['iteration'])
                ->where('execution_id = ?', (int) $execution->getExecutionId())
                ->where('step_key IN (?)', $loopSteps)
                ->where($parent === null ? 'parent_iteration IS NULL' : 'parent_iteration = ?', $parent)
                ->where('iteration IS NOT NULL')
                ->order('iteration DESC')
                ->limit(1)
        );
        return is_numeric($last) ? (int) $last : null;
    }

    /**
     * @param string[] $loopSteps
     * @return array<string, array{status: string, result: ?string, error: ?string}> by step
     */
    public function getItem(
        WorkflowExecutionInterface $execution,
        array $loopSteps,
        int $iteration,
        ?int $parent = null
    ): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->getTable(), ['step_key', 'status', 'result', 'error'])
                ->where('execution_id = ?', (int) $execution->getExecutionId())
                ->where('step_key IN (?)', $loopSteps)
                ->where($parent === null ? 'parent_iteration IS NULL' : 'parent_iteration = ?', $parent)
                ->where('iteration = ?', $iteration)
        );
        return array_column($rows, null, 'step_key');
    }

    /**
     * @param string[] $loopSteps
     * @return array<int, array{iteration: string, parent_iteration: ?string, step_key: string, error: ?string}>
     */
    public function getFailedItems(WorkflowExecutionInterface $execution, array $loopSteps, ?int $parent = null): array
    {
        if ($loopSteps === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();

        $select = $connection->select()
            ->from($this->getTable(), ['iteration', 'parent_iteration', 'step_key', 'error'])
            ->where('execution_id = ?', (int) $execution->getExecutionId())
            ->where('step_key IN (?)', $loopSteps)
            ->where('iteration IS NOT NULL')
            ->where('status = ?', WorkflowExecutionStepInterface::STATUS_FAILED)
            ->order('step_execution_id ASC');
        if ($parent !== null) {
            $select->where('parent_iteration = ?', $parent);
        }
        // A parent item failed if any of its children did. Count it once and keep the first reason.
        $failed = [];
        foreach ($connection->fetchAll($select) as $row) {
            $index = $parent === null ? $row['parent_iteration'] ?? $row['iteration'] : $row['iteration'];
            $failed[(int) $index] ??= ['iteration' => (string) $index] + $row;
        }
        return array_values($failed);
    }

    /**
     * Once on redelivery. Each inner item starts at its body's first step.
     *
     * @param string[] $entries
     */
    public function nestedItemCount(WorkflowExecutionInterface $execution, array $entries): int
    {
        if ($entries === []) {
            return 0;
        }
        $connection = $this->resourceConnection->getConnection();
        return (int) $connection->fetchOne(
            $connection->select()
                ->from($this->getTable(), ['COUNT(*)'])
                ->where('execution_id = ?', (int) $execution->getExecutionId())
                ->where('step_key IN (?)', $entries)
                ->where('parent_iteration IS NOT NULL')
        );
    }

    /**
     * Hundreds of records found for every item would fill the database.
     * Once an item is done, only the page of the run shows its results.
     *
     * @param string[] $loopSteps
     */
    public function shortenItem(
        WorkflowExecutionInterface $execution,
        array $loopSteps,
        int $iteration,
        ?int $parent = null
    ): void
    {
        $rows = $loopSteps === [] || $iteration < 0 ? [] : $this->getItem($execution, $loopSteps, $iteration, $parent);
        foreach ($rows as $stepKey => $row) {
            if (strlen((string) $row['result']) <= ShortResult::MIN_LENGTH) {
                continue;
            }
            $result = (array) json_decode((string) $row['result'], true);
            if (is_array($result['output'] ?? null)) {
                $isShown = max($parent ?? 0, $iteration) < self::LOOP_ITEMS_SHOWN
                    || $row['status'] === WorkflowExecutionStepInterface::STATUS_FAILED;
                $result['output'] = $isShown
                    ? (new ShortResult())->get($result['output'])
                    : (new ShortResult())->getSingleValues($result['output']);
            }
            $this->save($execution, $stepKey, ['result' => self::encode($result)], $iteration, $parent);
        }
    }

    /**
     * @param array<mixed> $data
     */
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
