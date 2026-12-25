<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

use MageOS\Workflows\Api\Data\WorkflowInterface;

/**
 * Snapshot-only membership test: does a single flat projection satisfy the
 * aggregated workflow's root conditions?
 *
 * Shared by both kinds of digest, planned ones and those of events, where it
 * runs for every event. Evaluation is zero-query by construction: the save-time
 * ProfileCheck guarantees the root conditions classify fully in-snapshot, so
 * no attribute miss ever reaches hydration.
 */
interface MembershipEvaluatorInterface
{
    /**
     * @param array<string, mixed> $flatItem a flat entity snapshot/projection
     */
    public function matches(WorkflowInterface $workflow, array $flatItem): bool;
}
