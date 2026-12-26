<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractLifecycleAction;

/**
 * Drops changes that aren't live yet.
 */
class DiscardDraft extends AbstractLifecycleAction
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    /**
     * @inheritDoc
     */
    protected function change(): int
    {
        $workflowId = $this->getWorkflowId();
        $this->lifecycle->discardDraft(
            $workflowId,
            $this->getIntParam('expected_version'),
            $this->getStringParam('expected_updated_at')
        );

        return $workflowId;
    }
}
