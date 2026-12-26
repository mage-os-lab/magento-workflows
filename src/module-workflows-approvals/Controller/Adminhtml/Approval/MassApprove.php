<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Controller\Adminhtml\Approval;

use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * "Approve" for the selected approvals
 */
class MassApprove extends AbstractMassDecide
{
    protected function getDecision(): string
    {
        return ApprovalInterface::STATUS_APPROVED;
    }
}
