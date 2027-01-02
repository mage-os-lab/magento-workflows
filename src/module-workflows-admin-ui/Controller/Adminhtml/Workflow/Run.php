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
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Execution\RunControl;

/**
 * Runs a workflow for one record that the user picked, or once without a record, and shows the run.
 */
class Run extends Action implements HttpPostActionInterface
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
        $redirect = $this->resultRedirectFactory->create();
        $entityId = $this->getRequest()->getParam('entity_id');
        try {
            $executionId = $this->runControl->start(
                (int) $this->getRequest()->getParam('workflow_id'),
                is_scalar($entityId) && ctype_digit(trim((string) $entityId)) ? (int) trim((string) $entityId) : null
            );
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $redirect->setRefererUrl();
        }
        $this->messageManager->addSuccessMessage(__('The workflow starts in a moment.'));

        return $redirect->setPath('mageos_workflows/execution/view', ['execution_id' => $executionId]);
    }
}
