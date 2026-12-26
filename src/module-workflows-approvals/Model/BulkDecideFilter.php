<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * Every open approval can be decided together with others, unless its step says no or an
 * approval needs details. Checked for every row, the list alone would only hide it.
 */
class BulkDecideFilter
{
    public function __construct(
        private readonly GateConfigReader $gateConfigReader
    ) {
    }

    public function isEligible(ApprovalInterface $task, string $decision): bool
    {
        return $task->getStatus() === ApprovalInterface::STATUS_OPEN && $this->gateConfigReader->isBulkAllowed(
            $task->getExecutionId(),
            $task->getStepKey(),
            $decision === ApprovalInterface::STATUS_APPROVED
        );
    }
}
