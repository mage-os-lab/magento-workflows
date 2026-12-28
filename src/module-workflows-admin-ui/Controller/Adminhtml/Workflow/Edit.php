<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\Framework\View\Result\PageFactory;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAdminUi\Model\Import\ImportedPoints;

/**
 * The form for shops without the visual editor. With it, there is one place to edit a workflow.
 */
class Edit extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $resultPageFactory,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly Registry $coreRegistry,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly EditorUrl $editorUrl,
        private readonly ImportedPoints $importedPoints
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $workflowId = (int) $this->getRequest()->getParam('workflow_id');
        if ($this->editorUrl->hasVisualEditor()) {
            /** @var Redirect $resultRedirect */
            $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

            return $resultRedirect->setUrl($this->editorUrl->get(
                $workflowId ?: null,
                (string) $this->getRequest()->getParam('entity_type')
            ));
        }

        if ($workflowId) {
            try {
                $workflow = $this->workflowRepository->getById($workflowId);
                $this->coreRegistry->register('mageos_current_workflow', $workflow);
                if ($workflow->getVersion() > 0 && $this->lifecycle->hasDraft($workflowId)) {
                    $this->messageManager->addNoticeMessage(__(
                        'This workflow has changes that aren\'t live yet, last saved by %1. This form shows the live '
                        . 'version. To see the changes, you need the visual editor (package mage-os/workflows-canvas).',
                        $this->lifecycle->getState($workflowId)['updatedBy'] ?? __('someone')
                    ));
                }
                foreach ($this->importedPoints->take($workflowId) as $point) {
                    $this->messageManager->addNoticeMessage($point);
                }
            } catch (NoSuchEntityException $e) {
                $this->messageManager->addErrorMessage(__('This workflow no longer exists.'));
                /** @var Redirect $resultRedirect */
                $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
                return $resultRedirect->setPath('mageos_workflows/workflow/index');
            }
        }

        /** @var \Magento\Backend\Model\View\Result\Page $resultPage */

        $resultPage = $this->resultPageFactory->create();
        $resultPage->setActiveMenu('MageOS_Workflows::workflow_index');
        $resultPage->getConfig()->getTitle()->prepend($workflowId ? __('Edit Workflow') : __('New Workflow'));
        return $resultPage;
    }
}
