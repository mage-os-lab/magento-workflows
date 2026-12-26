<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;

/**
 * "All workflows are paused", with the way back and what still goes on. Nothing while they aren't.
 */
class Paused extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly PauseSwitch $pauseSwitch,
        private readonly RunControl $runControl,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getNotice(): string
    {
        return (string) $this->pauseSwitch->getNotice();
    }

    public function canChange(): bool
    {
        return $this->_authorization->isAllowed('MageOS_Workflows::enable');
    }

    /**
     * Runs that started before the pause and still go on
     */
    public function countOpenRuns(): int
    {
        return array_sum($this->runControl->countOpen());
    }

    public function getOpenRunsUrl(): string
    {
        return $this->getUrl(
            'mageos_workflows/execution/index',
            ['_query' => ['filters' => ['status' => RunState::OPEN]]]
        );
    }

    /**
     * For MageOS_WorkflowsAdminUi/js/ask-json
     */
    public function getStartConfig(): string
    {
        return (string) json_encode([
            'url' => $this->getUrl('mageos_workflows/workflow/pauseAll'),
            'data' => ['paused' => 0],
        ]);
    }

    /**
     * For MageOS_WorkflowsAdminUi/js/ask-json
     */
    public function getCancelConfig(): string
    {
        return (string) json_encode([
            'url' => $this->getUrl('mageos_workflows/execution/cancelOpen'),
            'data' => ['all' => 1],
            'question' => [
                'title' => __('Cancel all runs?'),
                'message' => __('Their remaining steps won\'t run. What is done already stays.'),
                'yes' => __('Cancel the runs'),
                'no' => __('Let them finish'),
                'danger' => true,
            ],
        ]);
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml()
    {
        return $this->getNotice() === '' ? '' : parent::_toHtml();
    }
}
