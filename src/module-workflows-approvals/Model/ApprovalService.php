<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalDecisionResultInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\Exception\ApprovalDecisionException;
use MageOS\WorkflowsApprovals\Model\Notification\InboxMessages;
use Psr\Log\LoggerInterface;

/**
 * Records a decision and lets the run go on. The admin and REST both end up here.
 *
 * Works like Dispatcher::resumeWaiting(): claim the approval, claim the run,
 * store the result, then publish. Each claim is one conditional UPDATE, so of
 * two people only the first one decides. If publishing fails, all of it is
 * taken back.
 */
class ApprovalService
{
    public const TOPIC_RESUME = 'mageos.workflow.resume';

    /**
     * Somebody decided: uuid, title, decision, decided_by, note, is_for_customer, internal_note, workflow_id,
     * entity_type, entity_id
     */
    public const EVENT_DECIDED = 'mageos_workflows_approval_decided';

    private const APPROVAL_TABLE = 'mageos_workflow_approval';
    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    private const DECISIONS = [ApprovalInterface::STATUS_APPROVED, ApprovalInterface::STATUS_REJECTED];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PublisherInterface $publisher,
        private readonly DecisionPayloadValidator $payloadValidator,
        private readonly Assignee $assignee,
        private readonly NoteReaders $noteReaders,
        private readonly LoggerInterface $logger,
        private readonly Author $author,
        private readonly InboxMessages $inboxMessages,
        private readonly ManagerInterface $eventManager
    ) {
    }

    /**
     * @param string $uuid the approval
     * @param string $decision 'approved' | 'rejected'
     * @param string|null $note later steps can use it, for example in an email to the customer
     * @param array<string, mixed> $payload values the step asks for, by key
     * @param string $actorType 'admin' | 'integration'
     * @param string $actorId
     * @param string|null $internalNote only for the team
     * @return ApprovalDecisionResultInterface
     * @throws ApprovalDecisionException when the decision isn't possible (any more)
     * @throws NoSuchEntityException
     */
    public function decide(
        string $uuid,
        string $decision,
        ?string $note,
        array $payload,
        string $actorType,
        string $actorId,
        ?string $internalNote = null
    ): ApprovalDecisionResultInterface {
        if (!in_array($decision, self::DECISIONS, true)) {
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_INVALID_DECISION,
                new Phrase('Decision must be "approved" or "rejected".')
            );
        }
        $task = $this->loadTask($uuid);
        $executionId = (int) $task[ApprovalInterface::EXECUTION_ID];
        $stepKey = (string) $task[ApprovalInterface::STEP_KEY];
        $isApproved = $decision === ApprovalInterface::STATUS_APPROVED;

        // Everything that can be wrong with the input comes before the first claim
        $definition = $this->loadDefinition($executionId);
        $config = $definition->hasStep($stepKey) ? (array) ($definition->getStep($stepKey)['config'] ?? []) : [];
        $this->payloadValidator->validateNote($note);
        $this->payloadValidator->validateNote($internalNote);
        $coerced = $this->payloadValidator->validate($payload, $config['payload_fields'] ?? null, $isApproved);

        $role = $task[ApprovalInterface::ASSIGNEE_ROLE] ?? null;
        $user = $task[ApprovalInterface::ASSIGNEE_USER] ?? null;
        $userId = (int) ($task[ApprovalInterface::ASSIGNEE_USER_ID] ?? 0);
        if (!$this->assignee->includes($actorType, $actorId, $role, $user, $userId)) {
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_ROLE_REQUIRED,
                new Phrase($this->assignee->getRefusal($role, $user, $userId))
            );
        }
        if (!$isApproved && !empty($config['reject_needs_note'])) {
            $this->assertRejectionHasNote($definition, $stepKey, (string) $note, (string) $internalNote);
        }

        $connection = $this->resourceConnection->getConnection();
        $approvalTable = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);
        $executionTable = $this->resourceConnection->getTableName(self::EXECUTION_TABLE);
        $stepTable = $this->resourceConnection->getTableName(self::STEP_TABLE);
        $now = gmdate('Y-m-d H:i:s');

        $claimed = $connection->update(
            $approvalTable,
            [
                ApprovalInterface::STATUS => $decision,
                ApprovalInterface::DECIDED_BY_TYPE => $actorType,
                ApprovalInterface::DECIDED_BY_ID => $actorId,
                ApprovalInterface::DECISION_NOTE => $note,
                ApprovalInterface::INTERNAL_NOTE => $internalNote,
                ApprovalInterface::DECISION_PAYLOAD => $coerced !== [] ? $this->encode($coerced) : null,
                ApprovalInterface::DECIDED_AT => $now,
            ],
            ['uuid = ?' => $uuid, 'status = ?' => ApprovalInterface::STATUS_OPEN]
        );
        if ($claimed !== 1) {
            $current = (string) $connection->fetchOne(
                $connection->select()
                    ->from($approvalTable, [ApprovalInterface::STATUS])
                    ->where('uuid = ?', $uuid)
                    ->limit(1)
            );
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_ALREADY_DECIDED,
                match ($current) {
                    ApprovalInterface::STATUS_APPROVED => __('Somebody else was faster: this is approved already.'),
                    ApprovalInterface::STATUS_REJECTED => __('Somebody else was faster: this is rejected already.'),
                    ApprovalInterface::STATUS_EXPIRED => __('The time to decide is up.'),
                    default => __('Nobody has to decide this any more, because the run was canceled.'),
                }
            );
        }

        // The run may have gone on because the time was up, or already wait at a later
        // step. Then this decision comes too late.
        $execClaimed = $connection->update(
            $executionTable,
            [
                WorkflowExecutionInterface::STATUS => WorkflowExecutionInterface::STATUS_PENDING,
                'queued_at' => $now,
            ],
            [
                'execution_id = ?' => $executionId,
                'status = ?' => WorkflowExecutionInterface::STATUS_WAITING,
                'current_step = ?' => $stepKey,
            ]
        );
        if ($execClaimed !== 1) {
            $this->rollbackTaskClaim($connection, $approvalTable, $uuid, $decision);
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_EXECUTION_GONE,
                __('The time to decide is up, so the workflow went on without a decision.')
            );
        }

        $decidedBy = $this->getActorName($actorType, $actorId);
        $result = ['resolution' => $decision, 'decided_by' => $decidedBy];
        if ($note !== null && $note !== '') {
            $result['note'] = $note;
        }
        if ($coerced !== []) {
            $result['payload'] = $coerced;
        }

        $stepWhere = [
            'execution_id = ?' => $executionId,
            'step_key = ?' => $stepKey,
            'status = ?' => WorkflowExecutionStepInterface::STATUS_WAITING,
        ];
        $connection->update($stepTable, ['result' => $this->encode($result)], $stepWhere);

        try {
            $this->publisher->publish(self::TOPIC_RESUME, (string) $executionId);
        } catch (\Throwable $e) {
            $connection->update($stepTable, ['result' => null], $stepWhere);
            $connection->update(
                $executionTable,
                [WorkflowExecutionInterface::STATUS => WorkflowExecutionInterface::STATUS_WAITING],
                [
                    'execution_id = ?' => $executionId,
                    'status = ?' => WorkflowExecutionInterface::STATUS_PENDING,
                ]
            );
            $this->rollbackTaskClaim($connection, $approvalTable, $uuid, $decision);
            $this->logger->error(sprintf(
                'Approval decision on task %s could not publish resume of execution %d: %s',
                $uuid,
                $executionId,
                $e->getMessage()
            ), ['exception' => $e]);
            throw $e;
        }

        $this->logger->info('approval_decided', [
            'uuid' => $uuid,
            'execution_id' => $executionId,
            'decision' => $decision,
            'decided_by' => $actorType . ':' . $actorId,
        ]);

        $this->inboxMessages->markAsRead([$uuid]);
        $this->tellOthers([
            'uuid' => $uuid,
            'title' => (string) $task[ApprovalInterface::TITLE],
            'decision' => $decision,
            'decided_by' => $decidedBy,
            'note' => (string) $note,
            'is_for_customer' => in_array(NoteReaders::CUSTOMER, $this->noteReaders->get(
                $definition,
                $stepKey,
                $isApproved ? DecisionEffects::APPROVED : DecisionEffects::REJECTED
            ), true),
            'internal_note' => (string) $internalNote,
            'workflow_id' => (int) $task[ApprovalInterface::WORKFLOW_ID],
            'entity_type' => (string) $task[ApprovalInterface::ENTITY_TYPE],
            'entity_id' => (int) $task[ApprovalInterface::ENTITY_ID],
        ]);

        return new ApprovalDecisionResult($uuid, $decision, $executionId);
    }

    /**
     * For the page of the run and for later steps, which can put it into an email
     */
    private function getActorName(string $actorType, string $actorId): string
    {
        return $actorType === 'admin'
            ? $this->author->getFullName((int) $actorId)
            : (string) Author::getLabel(Author::API);
    }

    /**
     * @return array<string, mixed> the task row
     * @throws NoSuchEntityException
     */
    private function loadTask(string $uuid): array
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);
        $row = $connection->fetchRow(
            $connection->select()
                ->from($table)
                ->where('uuid = ?', $uuid)
                ->limit(1)
        );
        if (!is_array($row) || $row === []) {
            throw NoSuchEntityException::singleField('uuid', $uuid);
        }
        return $row;
    }

    /**
     * The workflow as it was when the run started
     *
     * @throws ApprovalDecisionException when the run no longer exists
     */
    private function loadDefinition(int $executionId): Definition
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::EXECUTION_TABLE);
        $snapshot = (string) $connection->fetchOne(
            $connection->select()
                ->from($table, [WorkflowExecutionInterface::DEFINITION_SNAPSHOT])
                ->where('execution_id = ?', $executionId)
                ->limit(1)
        );
        if ($snapshot === '') {
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_EXECUTION_GONE,
                __('The run that asked for this decision no longer exists.')
            );
        }
        return Definition::fromJson($snapshot);
    }

    /**
     * @throws ApprovalDecisionException
     */
    private function assertRejectionHasNote(
        Definition $definition,
        string $stepKey,
        string $note,
        string $internalNote
    ): void {
        $isPassedOn = $this->noteReaders->get($definition, $stepKey, DecisionEffects::REJECTED) !== [];
        // Other systems only know one note
        if (trim($note) === '' && ($isPassedOn || trim($internalNote) === '')) {
            throw new ApprovalDecisionException(
                ApprovalDecisionException::CODE_NOTE_REQUIRED,
                $isPassedOn
                    ? __('Say why you reject this. A later step passes your note on.')
                    : __('Say why you reject this.')
            );
        }
    }

    /**
     * The decision counts, whatever goes wrong with what others do about it
     *
     * @param array<string, int|string|bool> $data
     */
    private function tellOthers(array $data): void
    {
        try {
            $this->eventManager->dispatch(self::EVENT_DECIDED, $data);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('After the decision about the approval %s: %s', $data['uuid'], $e->getMessage()),
                ['exception' => $e]
            );
        }
    }

    /**
     * Roll a task claim back to open, clearing the decision audit fields. The
     * status guard on the just-written decision keeps the rollback from
     * clobbering a subsequent state.
     */
    private function rollbackTaskClaim(
        object $connection,
        string $approvalTable,
        string $uuid,
        string $decision
    ): void {
        $connection->update(
            $approvalTable,
            [
                ApprovalInterface::STATUS => ApprovalInterface::STATUS_OPEN,
                ApprovalInterface::DECIDED_BY_TYPE => null,
                ApprovalInterface::DECIDED_BY_ID => null,
                ApprovalInterface::DECISION_NOTE => null,
                ApprovalInterface::INTERNAL_NOTE => null,
                ApprovalInterface::DECISION_PAYLOAD => null,
                ApprovalInterface::DECIDED_AT => null,
            ],
            ['uuid = ?' => $uuid, 'status = ?' => $decision]
        );
    }

    private function encode(mixed $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES);
    }
}
