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
use MageOS\Workflows\Model\Lifecycle\VersionHistory;
use MageOS\Workflows\Model\Lifecycle\WorkflowHistory;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Versions, and who turned the workflow on or off, both newest first
 *
 * GET ?workflow_id => {"versions": [{version, createdAt, author, current, live, summary, changes, sameAs}],
 *     "drafts": [{id, createdAt, author, summary}],
 *     "events": [{type: enabled|disabled|paused|trial|imported|restored, at, author}]}
 */
class Versions extends AbstractJsonAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly VersionHistory $versionHistory,
        private readonly WorkflowHistory $workflowHistory
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        $workflowId = $this->getWorkflowId();

        return [
            'versions' => $this->versionHistory->getList($workflowId),
            'drafts' => $this->versionHistory->getDrafts($workflowId),
            'events' => $this->workflowHistory->get($workflowId),
        ];
    }
}
