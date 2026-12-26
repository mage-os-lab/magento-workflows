<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use MageOS\Workflows\Model\Lifecycle\VersionHistory;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractLifecycleAction;
use Psr\Log\LoggerInterface;

/**
 * Puts a former version (version=2) or an earlier draft (draft_id=5) into the
 * draft. For a version, an existing draft is only replaced with force=1. Either
 * way it stays available among the earlier drafts.
 */
class RestoreVersion extends AbstractLifecycleAction
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        WorkflowLifecycle $lifecycle,
        private readonly VersionHistory $versionHistory
    ) {
        parent::__construct($context, $logger, $lifecycle);
    }

    /**
     * @inheritDoc
     */
    protected function change(): int
    {
        $workflowId = $this->getWorkflowId();
        $draftId = $this->getIntParam('draft_id');
        $this->lifecycle->restore(
            $workflowId,
            $draftId !== null
                ? $this->versionHistory->getDraftFields($workflowId, $draftId)
                : $this->versionHistory->getFields($workflowId, (int) $this->getIntParam('version')),
            // The current draft joins the others, so nothing gets lost
            $draftId !== null || (bool) $this->getIntParam('force')
        );
        return $workflowId;
    }
}
