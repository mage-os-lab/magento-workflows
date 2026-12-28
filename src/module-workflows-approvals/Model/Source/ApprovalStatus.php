<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * The one list of words for the status of approvals
 */
class ApprovalStatus implements OptionSourceInterface
{
    /**
     * @return array<int, array<string, mixed>>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => ApprovalInterface::STATUS_OPEN, 'label' => __('Open')],
            ['value' => ApprovalInterface::STATUS_APPROVED, 'label' => __('Approved')],
            ['value' => ApprovalInterface::STATUS_REJECTED, 'label' => __('Rejected')],
            ['value' => ApprovalInterface::STATUS_EXPIRED, 'label' => __('Time is up')],
            ['value' => ApprovalInterface::STATUS_ORPHANED, 'label' => __('No longer needed')],
        ];
    }
}
