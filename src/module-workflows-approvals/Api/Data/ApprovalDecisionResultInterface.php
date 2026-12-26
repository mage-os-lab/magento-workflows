<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Api\Data;

/**
 * What was decided, and the run that goes on now
 *
 * @api
 */
interface ApprovalDecisionResultInterface
{
    /**
     * @return string
     */
    public function getUuid(): string;

    /**
     * @return string
     */
    public function getStatus(): string;

    /**
     * @return int
     */
    public function getExecutionId(): int;
}
