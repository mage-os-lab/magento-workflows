<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Execution;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use MageOS\Workflows\Model\Execution\RunControl;

class Cancel extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

    public function __construct(
        Action\Context $context,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $executionId = (int) $this->getRequest()->getParam('execution_id');
        if ($this->runControl->cancel($executionId)) {
            $this->messageManager->addSuccessMessage(__('The run was canceled.'));
        } else {
            $this->messageManager->addNoticeMessage(__('This run has already ended, so there was nothing to cancel.'));
        }
        return $this->resultRedirectFactory->create()->setRefererUrl();
    }
}
