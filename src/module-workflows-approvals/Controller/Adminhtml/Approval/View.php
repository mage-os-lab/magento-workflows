<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Controller\Adminhtml\Approval;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Registry;
use Magento\Framework\View\Result\PageFactory;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\WorkflowsApprovals\Api\ApprovalRepositoryInterface;

/**
 * The page of a run, with its question and the buttons on top
 */
class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_WorkflowsApprovals::approvals_view';

    /**
     * Emails and notifications link here, and they can't know the URL key of the reader's session
     *
     * @var string[]
     */
    protected $_publicActions = ['view'];

    public function __construct(
        Action\Context $context,
        private readonly PageFactory $resultPageFactory,
        private readonly ApprovalRepositoryInterface $approvalRepository,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly Registry $coreRegistry
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        try {
            $approval = $this->approvalRepository->getByUuid((string) $this->getRequest()->getParam('uuid'));
            $execution = $this->executionRepository->getById($approval->getExecutionId());
        } catch (NoSuchEntityException) {
            $this->messageManager->addErrorMessage(
                __('This approval no longer exists. Old runs are deleted after a while.')
            );
            /** @var Redirect $resultRedirect */
            $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
            return $resultRedirect->setPath('mageos_workflows_approvals/approval/index');
        }
        $this->coreRegistry->register('mageos_current_approval', $approval);
        $this->coreRegistry->register('mageos_current_execution', $execution);

        /** @var \Magento\Backend\Model\View\Result\Page $resultPage */

        $resultPage = $this->resultPageFactory->create();
        $resultPage->setActiveMenu('MageOS_WorkflowsApprovals::approval_index');
        $resultPage->getConfig()->getTitle()->prepend(__('Approval'));
        return $resultPage;
    }
}
