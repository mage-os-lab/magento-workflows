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
 * Starts a failed or cancelled run over, as a new run.
 */
class Retry extends Action implements HttpPostActionInterface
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
            $executionId = $this->runControl->retry($executionId);
            $this->messageManager->addSuccessMessage(__('The workflow starts over. This is the new run.'));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('*/*/view', ['execution_id' => $executionId]);
    }
}
