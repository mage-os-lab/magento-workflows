<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\AlreadyExistsException;
use MageOS\Workflows\Api\ApprovalTaskManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Execution\Uuid;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\Notification\InboxMessages;
use MageOS\WorkflowsApprovals\Model\Notification\ParkNotifier;

/**
 * Opens and closes approvals for the engine. Each change is one SQL statement, so
 * it can't overwrite a decision that is made at the same moment.
 */
class ApprovalTaskManager implements ApprovalTaskManagerInterface
{
    private const APPROVAL_TABLE = 'mageos_workflow_approval';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly InboxMessages $inboxMessages,
        private readonly GateConfigReader $gateConfigReader,
        private readonly ParkNotifier $parkNotifier,
        private readonly Assignee $assignee
    ) {
    }

    /**
     * @inheritDoc
     *
     * A run that is delivered twice finds its open approval again. INSERT first, because
     * SELECT first could open two. A question that is over is asked again: someone
     * continued a canceled run. People only hear about a new question.
     */
    public function createTask(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        string $title,
        string $instructions,
        string $dueAt,
        ?string $assigneeRole
    ): string {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);
        $executionId = (int) $execution->getExecutionId();

        $config = $this->gateConfigReader->getConfigOf($execution, $stepKey);
        $username = (string) ($config['assignee_user'] ?? '');
        $userId = $username === '' ? null : $this->assignee->getUserId($username);
        $uuid = Uuid::create();
        $question = [
            ApprovalInterface::TITLE => $title,
            ApprovalInterface::INSTRUCTIONS => $instructions !== '' ? $instructions : null,
            ApprovalInterface::ASSIGNEE_ROLE => $assigneeRole,
            ApprovalInterface::ASSIGNEE_USER => $username ?: null,
            ApprovalInterface::ASSIGNEE_USER_ID => $userId,
            ApprovalInterface::STATUS => ApprovalInterface::STATUS_OPEN,
            ApprovalInterface::DUE_AT => $dueAt,
            ApprovalInterface::REMIND_AT => ReminderTime::getNext($config['remind_every'] ?? null, $dueAt),
            ApprovalInterface::CREATED_AT => gmdate('Y-m-d H:i:s'),
        ];

        try {
            $connection->insert($table, [
                ApprovalInterface::UUID => $uuid,
                ApprovalInterface::EXECUTION_ID => $executionId,
                ApprovalInterface::STEP_KEY => $stepKey,
                ApprovalInterface::WORKFLOW_ID => (int) $execution->getWorkflowId(),
                ApprovalInterface::ENTITY_TYPE => $this->entityTypeOf($execution),
                ApprovalInterface::ENTITY_ID => (int) $execution->getEntityId(),
            ] + $question);
        } catch (\Exception $e) {
            if (!$e instanceof AlreadyExistsException && !$this->isDuplicateKeyException($e)) {
                throw $e;
            }
            $isNew = $this->askAgain($executionId, $stepKey, $question);
            $uuid = $this->getUuid($executionId, $stepKey);
            if (!$isNew) {
                return $uuid;
            }
        }
        $this->parkNotifier->notify($execution, $stepKey, $uuid, $title, $instructions, $dueAt, $userId);

        return $uuid;
    }

    /**
     * @inheritDoc
     *
     * Scoped to the open row only: a decision that already claimed this task
     * ('approved'/'rejected') must not be overwritten by a losing timeout race.
     */
    public function expireTask(int $executionId, string $stepKey): void
    {
        $this->close(ApprovalInterface::STATUS_EXPIRED, [
            'execution_id = ?' => $executionId,
            'step_key = ?' => $stepKey,
        ]);
    }

    /**
     * @inheritDoc
     *
     * Only 'open' tasks orphan — already-decided rows keep their audit trail.
     */
    public function orphanTasks(int $executionId): void
    {
        $this->close(ApprovalInterface::STATUS_ORPHANED, ['execution_id = ?' => $executionId]);
    }

    /**
     * @param array<string, int|string> $where
     */
    private function close(string $status, array $where): void
    {
        $where['status = ?'] = ApprovalInterface::STATUS_OPEN;
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);
        $select = $connection->select()->from($table, [ApprovalInterface::UUID]);
        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }
        $uuids = $connection->fetchCol($select);
        $connection->update($table, [ApprovalInterface::STATUS => $status], $where);
        $this->inboxMessages->markAsRead($uuids);
    }

    /**
     * Opens the approval of this step again. An open one stays as it is.
     *
     * @param array<string, int|string|null> $question
     */
    private function askAgain(int $executionId, string $stepKey, array $question): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);

        return $connection->update($table, $question + array_fill_keys([
            ApprovalInterface::DECIDED_BY_TYPE,
            ApprovalInterface::DECIDED_BY_ID,
            ApprovalInterface::DECISION_NOTE,
            ApprovalInterface::INTERNAL_NOTE,
            ApprovalInterface::DECISION_PAYLOAD,
            ApprovalInterface::DECIDED_AT,
        ], null), [
            'execution_id = ?' => $executionId,
            'step_key = ?' => $stepKey,
            'status != ?' => ApprovalInterface::STATUS_OPEN,
        ]) > 0;
    }

    private function getUuid(int $executionId, string $stepKey): string
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);

        return (string) $connection->fetchOne(
            $connection->select()
                ->from($table, [ApprovalInterface::UUID])
                ->where('execution_id = ?', $executionId)
                ->where('step_key = ?', $stepKey)
                ->limit(1)
        );
    }

    /**
     * The kind of record when the run started. The workflow may have changed since.
     */
    private function entityTypeOf(WorkflowExecutionInterface $execution): string
    {
        $raw = $execution->getContext();
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && is_array($decoded['workflow'] ?? null)) {
                return (string) ($decoded['workflow']['entity_type'] ?? '');
            }
        }
        return '';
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
}
