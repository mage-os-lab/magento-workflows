<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Event\ManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Model\Secrets\SecretMask;
use Psr\Log\LoggerInterface;

/**
 * A step failed for a reason that may go away, like a server that doesn't answer.
 * Try it again later and give up after the last attempt.
 *
 * Magento's queue drops a message whose consumer throws, so the run waits like after
 * a delay step: ResumeSweeper wakes it up.
 */
class RetryLater
{
    /** Minutes to wait after the first, second and third failure */
    public const WAIT_MINUTES = [5, 30, 120];

    /** Once per problem: a workflow starts to wait after errors, and nobody was told in the last week */
    public const EVENT_FIRST = 'workflow_retry_started';

    private const TOLD_FOR = 7 * 86400;

    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Executor $executor,
        private readonly SecretMask $secretMask,
        private readonly RunHistory $history,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly ManagerInterface $eventManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function handle(int $executionId, \Throwable $error): void
    {
        $connection = $this->resourceConnection->getConnection();
        $stepTable = $this->resourceConnection->getTableName(self::STEP_TABLE);
        $step = $connection->fetchRow(
            $connection->select()
                ->from($stepTable, ['step_execution_id', 'step_key', 'attempts', 'error'])
                ->where('execution_id = ?', $executionId)
                // Inside a loop, the loop waits: what its items did so far stays as it is
                ->where('iteration IS NULL')
                ->where('status IN (?)', [
                    WorkflowExecutionStepInterface::STATUS_PENDING,
                    WorkflowExecutionStepInterface::STATUS_RUNNING,
                ])
                ->order('step_execution_id DESC')
                ->limit(1)
        );
        $message = $this->secretMask->hide($error->getMessage());
        $minutes = $step ? self::WAIT_MINUTES[(int) $step['attempts']] ?? null : null;
        $now = time();
        $resumeAt = $minutes === null ? null : $now + $minutes * 60;
        if ($step && $error instanceof RetryForDay) {
            $resumeAt = $error->nextAttempt((int) $step['attempts'], $now);
        }
        if ($resumeAt === null) {
            $this->executor->fail($executionId, (string) ($step['error'] ?? null) ?: $message);
            return;
        }

        $connection->beginTransaction();
        try {
            $waiting = $connection->update(
                $this->resourceConnection->getTableName(self::EXECUTION_TABLE),
                [
                    'status' => WorkflowExecutionInterface::STATUS_WAITING,
                    'waiting_event' => null,
                    'waiting_for' => WorkflowExecutionInterface::WAITING_FOR_RETRY,
                ],
                [
                    'execution_id = ?' => $executionId,
                    'status IN (?)' => [
                        WorkflowExecutionInterface::STATUS_PENDING,
                        WorkflowExecutionInterface::STATUS_RUNNING,
                    ],
                ]
            );
            $connection->update(
                $stepTable,
                $waiting === 1 ? [
                    'status' => WorkflowExecutionStepInterface::STATUS_WAITING,
                    'error' => $step['error'] ?: $message,
                    'attempts' => new Expression('attempts + 1'),
                    'resume_at' => gmdate('Y-m-d H:i:s', $resumeAt),
                ] : [
                    // Someone cancelled the run in the meantime
                    'status' => WorkflowExecutionStepInterface::STATUS_SKIPPED,
                    'finished_at' => gmdate('Y-m-d H:i:s'),
                ],
                ['step_execution_id = ?' => (int) $step['step_execution_id']]
            );
            if ($waiting === 1) {
                $this->history->add(
                    [$executionId],
                    RunHistory::FAILED,
                    null,
                    (string) $step['step_key'],
                    $step['error'] ?: $message
                );
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        if ($waiting === 1) {
            $this->tell($executionId, (string) $step['step_key'], $step['error'] ?: $message);
        }
    }

    /**
     * It takes hours until the run fails, and until then nothing else says that there is a problem
     */
    private function tell(int $executionId, string $stepKey, string $error): void
    {
        try {
            $execution = $this->executionRepository->getById($executionId);
            $weekAgo = gmdate('Y-m-d H:i:s', time() - self::TOLD_FOR);
            // Claimed first, so that runs with the same problem tell it once
            $isNews = $execution->getMode() === WorkflowExecutionInterface::MODE_LIVE
                && $this->resourceConnection->getConnection()->update(
                    $this->resourceConnection->getTableName('mageos_workflow'),
                    ['retry_told_at' => gmdate('Y-m-d H:i:s')],
                    [
                        'workflow_id = ?' => $execution->getWorkflowId(),
                        'retry_told_at IS NULL OR retry_told_at <= ?' => $weekAgo,
                        'error_told_at IS NULL OR error_told_at <= ?' => $weekAgo,
                    ]
                ) > 0;
            if ($isNews) {
                $this->eventManager->dispatch(
                    self::EVENT_FIRST,
                    ['execution' => $execution, 'step_key' => $stepKey, 'error' => $error]
                );
            }
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Could not tell that run %d is tried again: %s', $executionId, $e->getMessage()),
                ['exception' => $e]
            );
        }
    }
}
