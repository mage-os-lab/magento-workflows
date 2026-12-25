<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Model\Queue\LostRuns;
use Psr\Log\LoggerInterface;

/**
 * Every minute, continues the runs whose waiting time is over (docs/08-execution-model.md).
 *
 * A run is claimed with an atomic update first, so two sweeps never continue it twice. Steps that
 * have been running for more than 30 minutes belong to a consumer that died, their run is sent to
 * the queue again. LostRuns looks after runs whose message got lost.
 */
class ResumeSweeper
{
    public const TOPIC_RESUME = 'mageos.workflow.resume';
    public const TOPIC_EXECUTE = 'mageos.workflow.execute';

    private const STEP_TABLE = 'mageos_workflow_execution_step';
    private const EXECUTION_TABLE = 'mageos_workflow_execution';

    private const ZOMBIE_CLAIM_MINUTES = 30;
    /** A few seconds. After a flood of orders, everything that waits a day is due at the same time. */
    private const BATCH_SIZE = 5000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PublisherInterface $publisher,
        private readonly LoggerInterface $logger,
        private readonly LostRuns $lostRuns
    ) {
    }

    public function execute(): void
    {
        $this->resumeDueDelays();
        $this->recoverZombies();
        $this->lostRuns->deliverAgain();
    }

    private function resumeDueDelays(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $executionTable = $this->resourceConnection->getTableName(self::EXECUTION_TABLE);
        $now = gmdate('Y-m-d H:i:s');

        $select = $this->selectSteps(
            WorkflowExecutionStepInterface::STATUS_WAITING,
            WorkflowExecutionInterface::STATUS_WAITING
        )->where('step.resume_at IS NOT NULL')->where('step.resume_at <= ?', $now);

        foreach (array_unique(array_map('intval', $connection->fetchCol($select))) as $executionId) {
            // Atomic claim: only one sweep transitions waiting -> pending
            $claimed = $connection->update(
                $executionTable,
                ['status' => WorkflowExecutionInterface::STATUS_PENDING, 'queued_at' => $now],
                [
                    'execution_id = ?' => $executionId,
                    'status = ?' => WorkflowExecutionInterface::STATUS_WAITING,
                ]
            );
            if ($claimed !== 1) {
                continue;
            }
            try {
                $this->publisher->publish(self::TOPIC_RESUME, (string) $executionId);
            } catch (\Throwable $e) {
                // Roll the claim back so the next sweep retries
                $connection->update(
                    $executionTable,
                    ['status' => WorkflowExecutionInterface::STATUS_WAITING],
                    [
                        'execution_id = ?' => $executionId,
                        'status = ?' => WorkflowExecutionInterface::STATUS_PENDING,
                    ]
                );
                $this->logger->error(
                    sprintf('Workflow resume sweeper could not publish execution %d: %s', $executionId, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }
    }

    /**
     * Steps of runs with this status. Those of other runs would fill the batch and
     * hold up everyone else: runs that got lost long ago keep their waiting step.
     */
    private function selectSteps(string $status, string $runStatus): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from(
                ['step' => $this->resourceConnection->getTableName(self::STEP_TABLE)],
                ['execution_id', 'step_execution_id']
            )
            ->join(
                ['run' => $this->resourceConnection->getTableName(self::EXECUTION_TABLE)],
                'run.execution_id = step.execution_id',
                []
            )
            ->where('step.status = ?', $status)
            ->where('run.status = ?', $runStatus)
            ->limit(self::BATCH_SIZE);
    }

    private function recoverZombies(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $stepTable = $this->resourceConnection->getTableName(self::STEP_TABLE);
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::ZOMBIE_CLAIM_MINUTES * 60);

        $select = $this->selectSteps(
            WorkflowExecutionStepInterface::STATUS_RUNNING,
            WorkflowExecutionInterface::STATUS_RUNNING
        )->where('step.claimed_at < ?', $cutoff)
            // The cron was off for so long that the merchant has to decide, see LostRuns
            ->where('step.claimed_at >= ?', gmdate('Y-m-d H:i:s', time() - LostRuns::UP_TO_SECONDS));

        foreach ($connection->fetchAll($select) as $row) {
            $stepExecutionId = (int) $row['step_execution_id'];
            $executionId = (int) $row['execution_id'];

            // Re-claim so the next sweep does not republish the same zombie
            $reclaimed = $connection->update(
                $stepTable,
                ['claimed_at' => gmdate('Y-m-d H:i:s')],
                [
                    'step_execution_id = ?' => $stepExecutionId,
                    'status = ?' => WorkflowExecutionStepInterface::STATUS_RUNNING,
                    'claimed_at < ?' => $cutoff,
                ]
            );
            if ($reclaimed !== 1) {
                continue;
            }

            $this->logger->warning(sprintf(
                'Workflow zombie recovery: republishing execution %d (step row %d claimed > %d min ago)',
                $executionId,
                $stepExecutionId,
                self::ZOMBIE_CLAIM_MINUTES
            ));

            try {
                $this->publisher->publish(self::TOPIC_EXECUTE, (string) $executionId);
            } catch (\Throwable $e) {
                $this->logger->error(
                    sprintf('Workflow zombie recovery could not publish execution %d: %s', $executionId, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }
    }
}
