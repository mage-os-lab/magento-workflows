<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Cron;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\GateConfigReader;
use MageOS\WorkflowsApprovals\Model\Notification\ParkNotifier;
use MageOS\WorkflowsApprovals\Model\ReminderTime;
use Psr\Log\LoggerInterface;

/**
 * Asks again about open approvals, as often as their step says
 */
class SendReminders
{
    private const BATCH_SIZE = 100;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly GateConfigReader $gateConfigReader,
        private readonly ParkNotifier $parkNotifier,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mageos_workflow_approval');
        $due = $connection->fetchAll(
            $connection->select()
                ->from($table)
                ->where('status = ?', ApprovalInterface::STATUS_OPEN)
                ->where('remind_at <= ?', gmdate('Y-m-d H:i:s'))
                ->order('remind_at')
                ->limit(self::BATCH_SIZE)
        );
        foreach ($due as $approval) {
            try {
                $this->remind($approval, $table);
            } catch (\Throwable $e) {
                $this->logger->error(
                    sprintf('Nobody was reminded of the approval %s: %s', $approval['uuid'], $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }
    }

    /**
     * The next time is stored first, so that nobody gets the same reminder twice
     *
     * @param array<string, string|null> $approval
     */
    private function remind(array $approval, string $table): void
    {
        $execution = $this->executionRepository->getById((int) $approval['execution_id']);
        $stepKey = (string) $approval['step_key'];
        $every = $this->gateConfigReader->getConfigOf($execution, $stepKey)['remind_every'] ?? null;
        $isMine = $this->resourceConnection->getConnection()->update(
            $table,
            [ApprovalInterface::REMIND_AT => ReminderTime::getNext($every, (string) $approval['due_at'])],
            [
                'approval_id = ?' => (int) $approval['approval_id'],
                'status = ?' => ApprovalInterface::STATUS_OPEN,
                'remind_at = ?' => $approval['remind_at'],
            ]
        );
        if ($isMine === 1) {
            $this->parkNotifier->notify(
                $execution,
                $stepKey,
                (string) $approval['uuid'],
                (string) $approval['title'],
                (string) $approval['instructions'],
                (string) $approval['due_at'],
                (int) $approval['assignee_user_id'],
                true
            );
        }
    }
}
