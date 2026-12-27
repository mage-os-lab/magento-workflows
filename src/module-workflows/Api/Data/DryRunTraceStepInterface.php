<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * One visited step of a dry-run trace, flattened for transport. Fan-out is
 * encoded by {@see getPathIds()} — a rejoined shared tail appears once carrying
 * every contributing path id. The arbitrarily-shaped nested fields (interpolated
 * config, condition detail, delay timing) travel as JSON strings so the contract
 * stays flat and forward-compatible.
 *
 * @api
 */
interface DryRunTraceStepInterface
{
    /**
     * @return string
     */
    public function getStepKey(): string;

    /**
     * @return string
     */
    public function getType(): string;

    /**
     * would_run | would_fail | skipped | production_stops_here
     *
     * @return string
     */
    public function getStatus(): string;

    /**
     * @return string[] path ids that pass through this step
     */
    public function getPathIds(): array;

    /**
     * Plain-language summary of what the step would do; null when not applicable.
     *
     * @return string|null
     */
    public function getWould(): ?string;

    /**
     * The single edge this step routes over, or null for a fan-out step (wait,
     * or an unevaluable branch/switch) whose routing is encoded by path ids.
     *
     * @return string|null
     */
    public function getEdgeTaken(): ?string;

    /**
     * @return string[] annotations (both-paths note, redaction badge, …)
     */
    public function getNotes(): array;

    /**
     * Interpolated config JSON, secrets already redacted.
     *
     * @return string
     */
    public function getConfig(): string;

    /**
     * Condition detail JSON ({serialized, result, revalidated}) or null.
     *
     * @return string|null
     */
    public function getCondition(): ?string;

    /**
     * Delay/wait timing JSON ({resume_at, clamped, timezone}) or null.
     *
     * @return string|null
     */
    public function getTiming(): ?string;

    /**
     * Which item of a loop this step ran for, counted from 0; null outside of a loop
     *
     * @return int|null
     */
    public function getIteration(): ?int;
}
