<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Cron;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use Psr\Log\LoggerInterface;

/**
 * Closes open approvals that nobody waits for any more, every minute:
 *
 *  - The run has ended: "orphaned". That's logged, it should have happened when
 *    the run ended.
 *  - The run goes on at another step: "expired". ResumeConsumer couldn't close the
 *    approval when its time was over.
 *
 * An approval of the current step is never touched, whatever the status of the
 * run: the step may just be starting or going on.
 */
class ReconcileApprovals
{
    private const BATCH_SIZE = 500;

    private const TERMINAL_STATUSES = [
        WorkflowExecutionInterface::STATUS_COMPLETE,
        WorkflowExecutionInterface::STATUS_CANCELLED,
        WorkflowExecutionInterface::STATUS_FAILED,
        WorkflowExecutionInterface::STATUS_SKIPPED,
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ApprovalTaskManagerInterface $approvalTaskManager,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $orphaned = 0;
        $expired = 0;
        foreach ($this->getLeftOver() as $row) {
            if (in_array($row['status'], self::TERMINAL_STATUSES, true)) {
                $this->approvalTaskManager->orphanTasks((int) $row['execution_id']);
                $orphaned++;
            } else {
                $this->approvalTaskManager->expireTask((int) $row['execution_id'], $row['step_key']);
                $expired++;
            }
        }

        if ($orphaned > 0 || $expired > 0) {
            $this->logger->warning('approval_reconciliation', ['orphaned' => $orphaned, 'expired' => $expired]);
        }
    }

    /**
     * @return array<int, array{execution_id: string, step_key: string, status: string}> status of the run
     */
    private function getLeftOver(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $hasEnded = $connection->quoteInto('execution.status IN (?)', self::TERMINAL_STATUSES);

        return $connection->fetchAll(
            $connection->select()
                ->from(
                    ['approval' => $this->resourceConnection->getTableName('mageos_workflow_approval')],
                    ['execution_id', 'step_key']
                )
                ->join(
                    ['execution' => $this->resourceConnection->getTableName('mageos_workflow_execution')],
                    'execution.execution_id = approval.execution_id',
                    ['status']
                )
                ->where('approval.status = ?', ApprovalInterface::STATUS_OPEN)
                ->where($hasEnded . ' OR NOT execution.current_step <=> approval.step_key')
                ->limit(self::BATCH_SIZE)
        );
    }
}
