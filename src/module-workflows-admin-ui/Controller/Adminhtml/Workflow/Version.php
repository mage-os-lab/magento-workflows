<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Lifecycle\VersionHistory;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * GET ?workflow_id&version => the fields of that version, named as in SaveJson.
 * Without a version: what an editor shows, and its state as "workflow".
 */
class Version extends AbstractJsonAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly VersionHistory $versionHistory,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly WorkflowRepositoryInterface $workflowRepository
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        $workflowId = $this->getWorkflowId();
        $version = $this->getIntParam('version');
        if ($version === null) {
            // The state first: a save in between is found as a conflict then, not missed
            return ['workflow' => $this->lifecycle->getState($workflowId)]
                + $this->lifecycle->getEditableFields($this->workflowRepository->getById($workflowId));
        }

        return ['workflow_id' => $workflowId, 'version' => $version]
            + $this->versionHistory->getFields($workflowId, $version);
    }
}
