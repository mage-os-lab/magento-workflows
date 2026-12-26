<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Api;

use MageOS\WorkflowsApprovals\Api\Data\ApprovalDecisionResultInterface;

/**
 * Decides an approval: POST /V1/workflow-approvals/:uuid/decision
 *
 * @api
 */
interface ApprovalManagementInterface
{
    /**
     * Decide, so that the run goes on
     *
     * @param string $uuid the approval
     * @param string $decision 'approved' | 'rejected'
     * @param string|null $note
     * @param string[] $payload values the step asks for, by key
     * @return \MageOS\WorkflowsApprovals\Api\Data\ApprovalDecisionResultInterface
     */
    public function decide(
        string $uuid,
        string $decision,
        ?string $note = null,
        array $payload = []
    ): ApprovalDecisionResultInterface;
}
