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
interface WorkflowExecutionStepInterface
{
    public const STEP_EXECUTION_ID = 'step_execution_id';
    public const EXECUTION_ID = 'execution_id';
    public const STEP_KEY = 'step_key';
    public const ITERATION = 'iteration';
    public const STATUS = 'status';
    public const RESULT = 'result';
    public const ERROR = 'error';
    public const RESUME_AT = 'resume_at';
    public const CLAIMED_AT = 'claimed_at';
    public const STARTED_AT = 'started_at';
    public const FINISHED_AT = 'finished_at';

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_WAITING = 'waiting';
    public const STATUS_COMPLETE = 'complete';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    /**
     * @return int|null
     */
    public function getStepExecutionId(): ?int;

    /**
     * @param int $id
     * @return $this
     */
    public function setStepExecutionId(int $id): self;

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
     * Which item of a loop this row belongs to, counted from 0; null outside of a loop
     *
     * @return int|null
     */
    public function getIteration(): ?int;

    /**
     * @param int|null $iteration
     * @return $this
     */
    public function setIteration(?int $iteration): self;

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
    public function getResult(): ?string;

    /**
     * @param string|null $result
     * @return $this
     */
    public function setResult(?string $result): self;

    /**
     * @return string|null
     */
    public function getError(): ?string;

    /**
     * @param string|null $error
     * @return $this
     */
    public function setError(?string $error): self;

    /**
     * @return string|null
     */
    public function getResumeAt(): ?string;

    /**
     * @param string|null $resumeAt
     * @return $this
     */
    public function setResumeAt(?string $resumeAt): self;

    /**
     * When the step began executing (MySQL datetime), or null while pending.
     * Additive getter (canvas execution overlay, 07): the value column already
     * exists; this exposes it on the contract so the …/steps endpoint and any
     * client can derive per-step duration.
     *
     * @return string|null
     */
    public function getStartedAt(): ?string;

    /**
     * @param string|null $startedAt
     * @return $this
     */
    public function setStartedAt(?string $startedAt): self;

    /**
     * When the step reached a terminal status (complete/failed/skipped), or
     * null while still pending/running/waiting. Additive getter.
     *
     * @return string|null
     */
    public function getFinishedAt(): ?string;

    /**
     * @param string|null $finishedAt
     * @return $this
     */
    public function setFinishedAt(?string $finishedAt): self;
}
