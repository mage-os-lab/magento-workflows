<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

/**
 * The immutable input to a dry-run: the definition being previewed (saved or
 * unsaved), its root conditions, and the subject — either a real entity
 * (type + id) or the values of an event. Workflow id/name are metadata for the
 * trace header; id is present only for saved-workflow runs.
 */
class DryRunRequest
{
    /**
     * @param array<string, mixed>|null $triggerPayload values of an event. They win over those of the record with its "entity_id"
     * @param array<string, mixed> $overrides trigger values to use instead of the entity's own
     * @param int[] $websiteIds websites the workflow runs for, none means every website
     */
    public function __construct(
        private readonly string $definitionJson,
        private readonly ?string $conditionsSerialized,
        private readonly string $entityType,
        private readonly ?int $entityId = null,
        private readonly ?array $triggerPayload = null,
        private readonly ?int $workflowId = null,
        private readonly string $workflowName = '',
        private readonly ?string $fanOut = null,
        private readonly string $triggerType = '',
        private readonly string $triggerRef = '',
        private readonly array $overrides = [],
        private readonly array $websiteIds = []
    ) {
    }

    /**
     * The same with another record
     *
     * @param array<string, mixed> $overrides
     */
    public function withEntity(int $entityId, array $overrides): self
    {
        return new self(
            $this->definitionJson,
            $this->conditionsSerialized,
            $this->entityType,
            $entityId,
            null,
            $this->workflowId,
            $this->workflowName,
            $this->fanOut,
            $this->triggerType,
            $this->triggerRef,
            $overrides,
            $this->websiteIds
        );
    }

    public function getDefinitionJson(): string
    {
        return $this->definitionJson;
    }

    public function getConditionsSerialized(): ?string
    {
        return $this->conditionsSerialized;
    }

    public function getEntityType(): string
    {
        return $this->entityType;
    }

    public function getEntityId(): ?int
    {
        return $this->entityId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTriggerPayload(): ?array
    {
        return $this->triggerPayload;
    }

    public function isSynthetic(): bool
    {
        return $this->triggerPayload !== null;
    }

    public function getWorkflowId(): ?int
    {
        return $this->workflowId;
    }

    public function getWorkflowName(): string
    {
        return $this->workflowName;
    }

    /**
     * What starts the workflow. Empty when unknown: the run then has the
     * entity's data, without the values only an event can add.
     */
    public function getTriggerType(): string
    {
        return $this->triggerType;
    }

    public function getTriggerRef(): string
    {
        return $this->triggerRef;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOverrides(): array
    {
        return $this->overrides;
    }

    /**
     * @return int[]
     */
    public function getWebsiteIds(): array
    {
        return $this->websiteIds;
    }

    /**
     * Raw fan_out clause JSON ({relation, cap}) of the workflow being previewed,
     * or null when it does not fan out. Drives the fan-out preview node.
     */
    public function getFanOut(): ?string
    {
        return $this->fanOut;
    }
}
