<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use MageOS\WorkflowsApprovals\Api\Data\ApprovalDecisionResultInterface;

/**
 * What was decided
 */
class ApprovalDecisionResult implements ApprovalDecisionResultInterface
{
    public function __construct(
        private readonly string $uuid,
        private readonly string $status,
        private readonly int $executionId
    ) {
    }

    public function getUuid(): string
    {
        return $this->uuid;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getExecutionId(): int
    {
        return $this->executionId;
    }
}
