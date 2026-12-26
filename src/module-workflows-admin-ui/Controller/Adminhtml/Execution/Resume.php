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
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Execution\RunControl;

/**
 * Goes on with a failed or cancelled run where it stopped.
 */
class Resume extends Action implements HttpPostActionInterface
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
        try {
            if ($this->runControl->continue($executionId)) {
                $this->messageManager->addSuccessMessage(__('The run goes on where it stopped.'));
            } else {
                $this->messageManager->addNoticeMessage(__('This run goes on already.'));
            }
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setRefererUrl();
    }
}
