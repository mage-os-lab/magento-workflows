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
interface WorkflowInterface
{
    public const WORKFLOW_ID = 'workflow_id';
    public const NAME = 'name';
    public const STATUS = 'status';
    public const TRIGGER_TYPE = 'trigger_type';
    public const TRIGGER_REF = 'trigger_ref';
    public const ENTITY_TYPE = 'entity_type';
    public const CONDITIONS_SERIALIZED = 'conditions_serialized';
    public const DEFINITION = 'definition';
    public const AGGREGATION = 'aggregation';
    public const VERSION = 'version';
    public const LOOP_GUARD_DEPTH = 'loop_guard_depth';
    public const FAN_OUT = 'fan_out';
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = 'updated_at';

    public const STATUS_DISABLED = 0;
    public const STATUS_ENABLED = 1;
    public const STATUS_SHADOW = 2;
    public const STATUS_SUSPENDED = 3;

    public const TRIGGER_TYPE_EVENT = 'event';
    public const TRIGGER_TYPE_SCHEDULE = 'schedule';
    public const TRIGGER_TYPE_MANUAL = 'manual';

    /**
     * Entity type of a scheduled or manual workflow that runs once, without a
     * record. Its steps fetch the data they need.
     */
    public const ENTITY_TYPE_NONE = 'none';

    /**
     * @return int|null
     */
    public function getWorkflowId(): ?int;

    /**
     * @param int $workflowId
     * @return $this
     */
    public function setWorkflowId(int $workflowId): self;

    /**
     * @return string
     */
    public function getName(): string;

    /**
     * @param string $name
     * @return $this
     */
    public function setName(string $name): self;

    /**
     * @return int
     */
    public function getStatus(): int;

    /**
     * @param int $status
     * @return $this
     */
    public function setStatus(int $status): self;

    /**
     * @return string
     */
    public function getTriggerType(): string;

    /**
     * @param string $triggerType
     * @return $this
     */
    public function setTriggerType(string $triggerType): self;

    /**
     * @return string
     */
    public function getTriggerRef(): string;

    /**
     * @param string $triggerRef
     * @return $this
     */
    public function setTriggerRef(string $triggerRef): self;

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
     * @return string|null
     */
    public function getConditionsSerialized(): ?string;

    /**
     * @param string|null $conditions
     * @return $this
     */
    public function setConditionsSerialized(?string $conditions): self;

    /**
     * Definition step-graph JSON (see docs/04-definition-format.md)
     *
     * @return string
     */
    public function getDefinition(): string;

    /**
     * @param string $definition
     * @return $this
     */
    public function setDefinition(string $definition): self;

    /**
     * Aggregation config JSON (batch aggregation, 05). Null = a per-entity
     * workflow; non-null = an aggregated workflow (the "kind" derivation).
     *
     * @return string|null
     */
    public function getAggregation(): ?string;

    /**
     * @param string|null $aggregation
     * @return $this
     */
    public function setAggregation(?string $aggregation): self;

    /**
     * @return int
     */
    public function getVersion(): int;

    /**
     * @param int $version
     * @return $this
     */
    public function setVersion(int $version): self;

    /**
     * @return int
     */
    public function getLoopGuardDepth(): int;

    /**
     * @param int $depth
     * @return $this
     */
    public function setLoopGuardDepth(int $depth): self;

    /**
     * Trigger-level fan-out config as raw JSON ({relation, cap}), or null when
     * the workflow dispatches one execution per triggering entity as usual.
     *
     * @return string|null
     */
    public function getFanOut(): ?string;

    /**
     * @param string|null $fanOut
     * @return $this
     */
    public function setFanOut(?string $fanOut): self;

    /**
     * @return int[]
     */
    public function getWebsiteIds(): array;

    /**
     * @param int[] $websiteIds
     * @return $this
     */
    public function setWebsiteIds(array $websiteIds): self;
}
