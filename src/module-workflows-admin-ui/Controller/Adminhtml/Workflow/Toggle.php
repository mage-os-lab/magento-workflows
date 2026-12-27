<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractLifecycleAction;
use Psr\Log\LoggerInterface;

/**
 * Turns a workflow on or off. Turning it on puts a draft live first, which
 * takes the permission to edit workflows.
 */
class Toggle extends AbstractLifecycleAction
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::enable';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        WorkflowLifecycle $lifecycle,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context, $logger, $lifecycle);
    }

    /**
     * "openRuns" says how many runs still work, wait or failed: {"going": 3, "retrying": 2, "failed": 1}, see
     * RunControl::countUnfinished().
     * Waits that follow published changes end on turn-off. Remaining runs can be canceled separately.
     *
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
        $enabled = $this->getIntParam('enabled');
        if ($enabled !== 0 && $enabled !== 1) {
            throw new \InvalidArgumentException((string) __('Say if the workflow should be on (1) or off (0).'));
        }
        if ($enabled === 0) {
            $this->lifecycle->disable($workflowId);
            return $workflowId;
        }
        if ($this->lifecycle->hasDraft($workflowId)
            && !$this->_authorization->isAllowed(Apply::ADMIN_RESOURCE)
        ) {
            throw new LocalizedException(__(
                'This workflow has changes that aren\'t live yet. '
                . 'Ask someone who may edit workflows to apply or discard them first.'
            ));
        }
        $this->lifecycle->apply(
            $workflowId,
            true,
            $this->getIntParam('expected_version'),
            $this->getStringParam('expected_updated_at')
        );
        return $workflowId;
    }
}
