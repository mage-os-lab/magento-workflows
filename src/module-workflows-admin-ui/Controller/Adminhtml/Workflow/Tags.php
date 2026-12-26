<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\ResourceModel\WorkflowTags;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Replaces the tags of a workflow. They are live at once.
 */
class Tags extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowTags $tags
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $workflowId = (int) $this->workflowRepository->getById($this->getWorkflowId())->getWorkflowId();
        $tags = $this->tags->save($workflowId, explode(',', (string) $this->getStringParam('tags')));

        return ['ok' => true, 'tags' => $tags, 'used' => $this->tags->getAll()];
    }
}
