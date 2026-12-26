<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Execution;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Cancels all waiting and running runs of a workflow, or with all=1 of every workflow.
 * With before_version only runs of older versions. Offered when a workflow is turned off,
 * when changes went live, or when all are paused.
 */
class CancelOpen extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::enable';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $workflowId = $this->getIntParam('all') === 1 ? null : $this->getWorkflowId();

        return ['ok' => true, 'cancelled' => $this->runControl->cancelAll(
            $workflowId,
            null,
            $this->getIntParam('before_version')
        )];
    }
}
