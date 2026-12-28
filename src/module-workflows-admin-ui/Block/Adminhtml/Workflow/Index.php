<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow;

use Magento\Backend\Block\Widget\Container;
use Magento\Backend\Block\Widget\Context;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * Shortcuts on the workflow list, including actions that depend on the merchant's permissions.
 */
class Index extends Container
{
    /**
     * @var string
     */
    protected $_template = 'MageOS_WorkflowsAdminUi::workflow/index.phtml';

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly EditorUrl $editorUrl,
        private readonly AuthorizationInterface $authorization,
        private readonly PauseSwitch $pauseSwitch,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function canCreate(): bool
    {
        return $this->authorization->isAllowed('MageOS_Workflows::manage');
    }

    public function getCreateUrl(): string
    {
        return $this->editorUrl->get();
    }

    public function canManageConnections(): bool
    {
        return $this->authorization->isAllowed('MageOS_Workflows::secrets');
    }

    public function isReadOnly(): bool
    {
        return !$this->canCreate()
            && !$this->authorization->isAllowed('MageOS_Workflows::enable')
            && !$this->authorization->isAllowed('MageOS_Workflows::manual_run');
    }

    /**
     * No pause control before the first workflow or while a pause is already in effect.
     *
     * @return array<string, mixed>
     */
    public function getPauseAction(): array
    {
        if ($this->getData('is_empty')
            || !$this->authorization->isAllowed('MageOS_Workflows::enable')
            || $this->pauseSwitch->isPaused()
        ) {
            return [];
        }
        return [
            'MageOS_WorkflowsAdminUi/js/ask-json' => [
                'url' => $this->getUrl('mageos_workflows/workflow/pauseAll'),
                'data' => ['paused' => 1],
                'question' => [
                    'title' => __('Pause all workflows?'),
                    'message' => __(
                        'Runs already in progress will continue. Events during the pause won\'t start a run, '
                        . 'even after workflows resume.'
                    ),
                    'fields' => [[
                        'name' => 'until',
                        'type' => 'date',
                        'min' => $this->_localeDate->date()->modify('+1 day')->format('Y-m-d'),
                        'label' => __('Resume on'),
                        'hint' => __('Leave this empty to resume manually. Otherwise, runs resume at midnight.'),
                    ]],
                    'yes' => __('Pause all workflows'),
                ],
            ],
        ];
    }
}
