<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Workflow;

use Magento\Backend\Block\Widget\Button\SplitButton;
use Magento\Backend\Block\Widget\Container;
use Magento\Backend\Block\Widget\Context;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * The buttons above the workflows: help, pause all, and create one: empty, from a template or from a file.
 */
class Index extends Container
{
    /**
     * @var string
     */
    protected $_template = 'MageOS_WorkflowsAdminUi::workflow/index.phtml';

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

    /**
     * @inheritDoc
     */
    protected function _construct(): void
    {
        parent::_construct();
        $this->buttonList->add('help', [
            'label' => __('How workflows work'),
            'onclick' => sprintf("setLocation('%s')", $this->getUrl('mageos_workflows/help/index')),
        ]);
        // Without a workflow there is nothing to pause
        if (!$this->getData('is_empty')
            && $this->authorization->isAllowed('MageOS_Workflows::enable')
            && !$this->pauseSwitch->isPaused()
        ) {
            $this->buttonList->add('pause', [
                'label' => __('Pause all'),
                'data_attribute' => ['mage-init' => ['MageOS_WorkflowsAdminUi/js/ask-json' => [
                    'url' => $this->getUrl('mageos_workflows/workflow/pauseAll'),
                    'data' => ['paused' => 1],
                    'question' => [
                        'title' => __('Pause all workflows?'),
                        'message' => __(
                            'What happens in the shop in the meantime starts none of them, also not later. '
                            . 'Runs that started before go on.'
                        ),
                        'fields' => [[
                            'name' => 'until',
                            'type' => 'date',
                            'min' => $this->_localeDate->date()->modify('+1 day')->format('Y-m-d'),
                            'label' => __('Start them again on'),
                            'hint' => __('As soon as this day begins. Without a day, somebody has to start them.'),
                        ]],
                        'yes' => __('Pause all workflows'),
                    ],
                ]]],
            ]);
        }
        if (!$this->canCreate()) {
            return;
        }
        $this->buttonList->add('create', [
            'label' => __('Create workflow'),
            'class' => 'add primary',
            'button_class' => '',
            'class_name' => SplitButton::class,
            'dropdown_button_aria_label' => __('Start with'),
            'options' => [
                'blank' => [
                    'label' => __('Empty workflow'),
                    'onclick' => sprintf("setLocation('%s')", $this->editorUrl->get()),
                    'default' => true,
                ],
                'template' => [
                    'label' => __('Start from a template'),
                    'onclick' => sprintf("setLocation('%s')", $this->getUrl('mageos_workflows/template/index')),
                ],
                'import' => [
                    'label' => __('Open a file'),
                    'onclick' => "document.getElementById('mageos-workflow-import-file').click()",
                ],
            ],
        ]);
    }
}
