<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\ResourceModel\WorkflowTags;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * Copies a workflow and opens the copy, which is off.
 */
class Duplicate extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly WorkflowTags $tags,
        private readonly EditorUrl $editorUrl
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $workflowId = (int) $this->getRequest()->getParam('workflow_id');
        try {
            $copyId = $this->lifecycle->duplicate($workflowId);
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(__('This workflow no longer exists.'));
            return $redirect->setPath('*/*/index');
        } catch (AuthorizationException $e) {
            $this->messageManager->addErrorMessage(__('This workflow can\'t be copied. %1', $e->getMessage()));
            return $redirect->setRefererUrl();
        }
        $this->tags->save($copyId, $this->tags->get([$workflowId])[$workflowId] ?? []);
        $this->messageManager->addSuccessMessage(__('This is the copy. It is off until you turn it on.'));

        return $redirect->setUrl($this->editorUrl->get($copyId));
    }
}
