<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

/**
 * One step in the result of a test. The steps are a flat list. A step that several
 * ways lead to is in there once, with the IDs of all of them (getPathIds()).
 *
 * Only these IDs and the notes are added later, everything else is fixed.
 */
class TraceStep
{
    /** @var string[] */
    private array $pathIds = [];

    /** @var string[] */
    private array $notes;

    private ?int $parentIteration = null;

    private bool $stale = false;

    private ?string $error = null;

    /**
     * @param array<string, mixed> $config interpolated config, secrets already redacted
     * @param array{serialized: string, result: bool, revalidated: bool}|null $condition
     * @param array{resume_at: string, clamped: bool, timezone: string}|null $timing
     * @param string[] $notes
     * @param array<string, mixed> $output what later steps can use, or what a condition step found
     */
    public function __construct(
        private readonly string $stepKey,
        private readonly string $type,
        private TraceStepStatus $status,
        private readonly ?string $would = null,
        private readonly array $config = [],
        private readonly ?array $condition = null,
        private readonly ?array $timing = null,
        private readonly ?string $edgeTaken = null,
        array $notes = [],
        private readonly array $output = [],
        private ?int $iteration = null
    ) {
        $this->notes = array_values($notes);
    }

    /**
     * Which item of a loop this step ran for, counted from 0; null outside of a loop
     */
    public function getIteration(): ?int
    {
        return $this->iteration;
    }

    public function setIteration(int $iteration, ?int $parent = null): void
    {
        $this->iteration = $iteration;
        $this->parentIteration = $parent;
    }

    public function getParentIteration(): ?int
    {
        return $this->parentIteration;
    }

    public function getStepKey(): string
    {
        return $this->stepKey;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getStatus(): TraceStepStatus
    {
        return $this->status;
    }

    public function setStatus(TraceStepStatus $status): void
    {
        $this->status = $status;
    }

    /**
     * @return string[]
     */
    public function getPathIds(): array
    {
        return $this->pathIds;
    }

    public function addPathId(string $pathId): void
    {
        if (!in_array($pathId, $this->pathIds, true)) {
            $this->pathIds[] = $pathId;
        }
    }

    public function getWould(): ?string
    {
        return $this->would;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @return array{serialized: string, result: bool, revalidated: bool}|null
     */
    public function getCondition(): ?array
    {
        return $this->condition;
    }

    /**
     * @return array{resume_at: string, clamped: bool, timezone: string}|null
     */
    public function getTiming(): ?array
    {
        return $this->timing;
    }

    public function getEdgeTaken(): ?string
    {
        return $this->edgeTaken;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOutput(): array
    {
        return $this->output;
    }

    /**
     * @return string[]
     */
    public function getNotes(): array
    {
        return $this->notes;
    }

    public function addNote(string $note): void
    {
        $this->notes[] = $note;
    }

    /**
     * Why it would fail, without anything around it
     */
    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(string $error): self
    {
        $this->error = $error;

        return $this;
    }

    /**
     * Whether this step looked at data that an earlier step would have changed. A real run can find something else.
     */
    public function isStale(): bool
    {
        return $this->stale;
    }

    public function markStale(): void
    {
        $this->stale = true;
        $this->addNote((string) __(
            'A test changes nothing, so this step looked at the data from before the earlier steps. '
            . 'A real run can find something else.'
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'step_key' => $this->stepKey,
            ...($this->parentIteration === null ? [] : ['parent_iteration' => $this->parentIteration]),
            'iteration' => $this->iteration,
            'type' => $this->type,
            'status' => $this->status->value,
            'path_ids' => $this->pathIds,
            'would' => $this->would,
            'config' => $this->config,
            'condition' => $this->condition,
            'timing' => $this->timing,
            'edge_taken' => $this->edgeTaken,
            'output' => $this->output,
            'notes' => $this->notes,
            'stale' => $this->stale,
        ];
    }
}
