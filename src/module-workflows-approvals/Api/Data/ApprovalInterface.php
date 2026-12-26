<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Api\Data;

/**
 * One question to a person, and the decision. Other systems get its UUID, never its ID.
 *
 * @api
 */
interface ApprovalInterface
{
    public const APPROVAL_ID = 'approval_id';
    public const UUID = 'uuid';
    public const EXECUTION_ID = 'execution_id';
    public const STEP_KEY = 'step_key';
    public const WORKFLOW_ID = 'workflow_id';
    public const ENTITY_TYPE = 'entity_type';
    public const ENTITY_ID = 'entity_id';
    public const TITLE = 'title';
    public const INSTRUCTIONS = 'instructions';
    public const ASSIGNEE_ROLE = 'assignee_role';
    public const ASSIGNEE_USER = 'assignee_user';
    public const ASSIGNEE_USER_ID = 'assignee_user_id';
    public const STATUS = 'status';
    public const DUE_AT = 'due_at';
    public const REMIND_AT = 'remind_at';
    public const DECIDED_BY_TYPE = 'decided_by_type';
    public const DECIDED_BY_ID = 'decided_by_id';
    public const DECISION_NOTE = 'decision_note';
    public const INTERNAL_NOTE = 'internal_note';
    public const DECISION_PAYLOAD = 'decision_payload';
    public const CREATED_AT = 'created_at';
    public const DECIDED_AT = 'decided_at';

    public const STATUS_OPEN = 'open';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_ORPHANED = 'orphaned';

    public const DECIDER_ADMIN = 'admin';
    public const DECIDER_INTEGRATION = 'integration';

    /**
     * @return string
     */
    public function getUuid(): string;

    /**
     * @param string $uuid
     * @return $this
     */
    public function setUuid(string $uuid): self;

    /**
     * @return int
     */
    public function getExecutionId(): int;

    /**
     * @param int $executionId
     * @return $this
     */
    public function setExecutionId(int $executionId): self;

    /**
     * @return string
     */
    public function getStepKey(): string;

    /**
     * @param string $stepKey
     * @return $this
     */
    public function setStepKey(string $stepKey): self;

    /**
     * @return int
     */
    public function getWorkflowId(): int;

    /**
     * @param int $workflowId
     * @return $this
     */
    public function setWorkflowId(int $workflowId): self;

    /**
     * @return string
     */
    public function getEntityType(): string;

    /**
     * @param string $entityType
     * @return $this
     */
    public function setEntityType(string $entityType): self;

    /**
     * @return int
     */
    public function getEntityId(): int;

    /**
     * @param int $entityId
     * @return $this
     */
    public function setEntityId(int $entityId): self;

    /**
     * @return string
     */
    public function getTitle(): string;

    /**
     * @param string $title
     * @return $this
     */
    public function setTitle(string $title): self;

    /**
     * @return string|null
     */
    public function getInstructions(): ?string;

    /**
     * @param string|null $instructions
     * @return $this
     */
    public function setInstructions(?string $instructions): self;

    /**
     * @return string|null
     */
    public function getAssigneeRole(): ?string;

    /**
     * @param string|null $assigneeRole
     * @return $this
     */
    public function setAssigneeRole(?string $assigneeRole): self;

    /**
     * @return string|null username of the only person who may decide, as the workflow has it
     */
    public function getAssigneeUser(): ?string;

    /**
     * @param string|null $username
     * @return $this
     */
    public function setAssigneeUser(?string $username): self;

    /**
     * @return int|null the account the question was asked, which is who may decide
     */
    public function getAssigneeUserId(): ?int;

    /**
     * @param int|null $userId
     * @return $this
     */
    public function setAssigneeUserId(?int $userId): self;

    /**
     * @return string
     */
    public function getStatus(): string;

    /**
     * @param string $status
     * @return $this
     */
    public function setStatus(string $status): self;

    /**
     * @return string|null
     */
    public function getDueAt(): ?string;

    /**
     * @param string|null $dueAt
     * @return $this
     */
    public function setDueAt(?string $dueAt): self;

    /**
     * @return string|null
     */
    public function getDecidedByType(): ?string;

    /**
     * @param string|null $decidedByType
     * @return $this
     */
    public function setDecidedByType(?string $decidedByType): self;

    /**
     * @return string|null
     */
    public function getDecidedById(): ?string;

    /**
     * @param string|null $decidedById
     * @return $this
     */
    public function setDecidedById(?string $decidedById): self;

    /**
     * @return string|null what later steps can use
     */
    public function getDecisionNote(): ?string;

    /**
     * @param string|null $decisionNote
     * @return $this
     */
    public function setDecisionNote(?string $decisionNote): self;

    /**
     * @return string|null what only the team reads
     */
    public function getInternalNote(): ?string;

    /**
     * @param string|null $internalNote
     * @return $this
     */
    public function setInternalNote(?string $internalNote): self;

    /**
     * @return string|null
     */
    public function getDecisionPayload(): ?string;

    /**
     * @param string|null $decisionPayload
     * @return $this
     */
    public function setDecisionPayload(?string $decisionPayload): self;

    /**
     * @return string|null
     */
    public function getCreatedAt(): ?string;

    /**
     * @param string|null $createdAt
     * @return $this
     */
    public function setCreatedAt(?string $createdAt): self;

    /**
     * @return string|null
     */
    public function getDecidedAt(): ?string;

    /**
     * @param string|null $decidedAt
     * @return $this
     */
    public function setDecidedAt(?string $decidedAt): self;
}
