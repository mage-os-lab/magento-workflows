<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractLifecycleAction;
use Psr\Log\LoggerInterface;

/**
 * Makes the draft live as a new version. Runs that already started go on with the version
 * they started with: "openRuns" says how many, and execution/retryNow moves those that
 * wait after an error to the new one, with "failed" also those that failed lately.
 */
class Apply extends AbstractLifecycleAction
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        WorkflowLifecycle $lifecycle,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context, $logger, $lifecycle);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array|Json
    {
        $answer = parent::respond();
        if (is_array($answer)) {
            $answer['openRuns'] = $this->runControl->countUnfinished($this->getWorkflowId());
        }
        return $answer;
    }

    /**
     * @inheritDoc
     */
    protected function change(): int
    {
        $workflowId = $this->getWorkflowId();
        $this->lifecycle->apply(
            $workflowId,
            false,
            $this->getIntParam('expected_version'),
            $this->getStringParam('expected_updated_at')
        );
        return $workflowId;
    }
}
