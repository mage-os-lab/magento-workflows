<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * @api
 */
interface WorkflowExecutionInterface
{
    public const EXECUTION_ID = 'execution_id';
    public const UUID = 'uuid';
    public const WORKFLOW_ID = 'workflow_id';
    public const WORKFLOW_VERSION = 'workflow_version';
    public const DEFINITION_SNAPSHOT = 'definition_snapshot';
    public const ENTITY_ID = 'entity_id';
    public const STORE_ID = 'store_id';
    public const STATUS = 'status';
    public const TRIGGER_TYPE = 'trigger_type';
    public const MODE = 'mode';
    public const CONTEXT = 'context';
    public const CHAIN_DEPTH = 'chain_depth';
    public const CURRENT_STEP = 'current_step';
    public const WAITING_EVENT = 'waiting_event';
    public const WAITING_FOR = 'waiting_for';
    public const ORIGIN_UUID = 'origin_uuid';
    public const TRIGGERED_AT = 'triggered_at';
    public const COMPLETED_AT = 'completed_at';

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_WAITING = 'waiting';
    public const STATUS_COMPLETE = 'complete';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    /** What a waiting run waits for: a time, an event, a decision, or its next attempt after an error */
    public const WAITING_FOR_PUBLISHED = 'published_time';
    public const WAITING_FOR_TIME = 'time';
    public const WAITING_FOR_EVENT = 'event';
    public const WAITING_FOR_APPROVAL = 'approval';
    public const WAITING_FOR_RETRY = 'retry';

    /**
     * A normal run, or the saved result of a test. A normal run can be without effects
     * too: when the workflow is in test mode.
     */
    public const MODE_LIVE = 'live';
    public const MODE_DRY_RUN = 'dry_run';

    /**
     * @return int|null
     */
    public function getExecutionId(): ?int;

    /**
     * @param int $executionId
     * @return $this
     */
    public function setExecutionId(int $executionId): self;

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
    public function getWorkflowId(): int;

    /**
     * @param int $workflowId
     * @return $this
     */
    public function setWorkflowId(int $workflowId): self;

    /**
     * @return int
     */
    public function getWorkflowVersion(): int;

    /**
     * @param int $version
     * @return $this
     */
    public function setWorkflowVersion(int $version): self;

    /**
     * Full definition JSON pinned at trigger time; resumption never depends on the live definition
     *
     * @return string
     */
    public function getDefinitionSnapshot(): string;

    /**
     * @param string $definition
     * @return $this
     */
    public function setDefinitionSnapshot(string $definition): self;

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
     * @return int
     */
    public function getStoreId(): int;

    /**
     * @param int $storeId
     * @return $this
     */
    public function setStoreId(int $storeId): self;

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
     * Trigger type that dispatched this execution (one of
     * WorkflowInterface::TRIGGER_TYPE_*); null on legacy rows predating this column
     *
     * @return string|null
     */
    public function getTriggerType(): ?string;

    /**
     * @param string|null $triggerType
     * @return $this
     */
    public function setTriggerType(?string $triggerType): self;

    /**
     * Execution mode (live|dry_run); defaults to live
     *
     * @return string
     */
    public function getMode(): string;

    /**
     * @param string $mode
     * @return $this
     */
    public function setMode(string $mode): self;

    /**
     * Context bag JSON: {trigger: {...}, steps: {...}, workflow: {...}}
     *
     * @return string|null
     */
    public function getContext(): ?string;

    /**
     * @param string|null $context
     * @return $this
     */
    public function setContext(?string $context): self;

    /**
     * @return int
     */
    public function getChainDepth(): int;

    /**
     * @param int $chainDepth
     * @return $this
     */
    public function setChainDepth(int $chainDepth): self;

    /**
     * @return string|null
     */
    public function getCurrentStep(): ?string;

    /**
     * @param string|null $stepKey
     * @return $this
     */
    public function setCurrentStep(?string $stepKey): self;

    /**
     * Event name a wait step parked this execution on (null outside waits)
     *
     * @return string|null
     */
    public function getWaitingEvent(): ?string;

    /**
     * @param string|null $event
     * @return $this
     */
    public function setWaitingEvent(?string $event): self;

    /**
     * What a waiting run waits for: time, event, approval or retry. Null when it doesn't wait.
     *
     * @return string|null
     */
    public function getWaitingFor(): ?string;

    /**
     * @param string|null $waitingFor
     * @return $this
     */
    public function setWaitingFor(?string $waitingFor): self;

    /**
     * Async-events trace UUID of the event that caused this execution, stamped
     * on fan-out children from the trigger payload's origin.trace_uuid; null for
     * ordinary executions. Correlates every child of one source event in
     * the grid's "caused by" filter.
     *
     * @return string|null
     */
    public function getOriginUuid(): ?string;

    /**
     * @param string|null $originUuid
     * @return $this
     */
    public function setOriginUuid(?string $originUuid): self;

    /**
     * When the run was started, in UTC
     *
     * @return string|null
     */
    public function getTriggeredAt(): ?string;

    /**
     * When the run ended, in UTC; null while it is open
     *
     * @return string|null
     */
    public function getCompletedAt(): ?string;
}
