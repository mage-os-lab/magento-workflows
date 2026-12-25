<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

/**
 * A step in GET /V1/workflow-executions/:executionId/steps.
 *
 * What the step returned isn't here, because it can contain secrets. edge_taken only says which way
 * the run took, and error_summary is the first line of the error without secrets.
 *
 * @api
 */
interface ExecutionStepStateInterface
{
    /**
     * @return string
     */
    public function getStepKey(): string;

    /**
     * pending | running | waiting | complete | failed | skipped
     *
     * @return string
     */
    public function getStatus(): string;

    /**
     * @return string|null
     */
    public function getStartedAt(): ?string;

    /**
     * @return string|null
     */
    public function getFinishedAt(): ?string;

    /**
     * The edge this step routed over, using Definition::getStepEdges naming
     * (`on_true`/`on_false`, `case:<key>`/`default`, `on_event`/`on_timeout`),
     * or null for a linear/unrouted step. Derived from safe result keys only.
     *
     * @return string|null
     */
    public function getEdgeTaken(): ?string;

    /**
     * Redacted, truncated first line of the step error, or null when the step
     * did not fail. Never the raw error blob.
     *
     * @return string|null
     */
    public function getErrorSummary(): ?string;

    /**
     * Which item of a loop this row belongs to, counted from 0; null outside of a loop
     *
     * @return int|null
     */
    public function getIteration(): ?int;
}
