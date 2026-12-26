<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Ui\Component\MassAction;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Ui\Component\Action;
use MageOS\WorkflowsAdminExtension\Model\StartableWorkflows;

/**
 * "Run a workflow" with one entry per workflow. Hidden if there is none.
 */
class RunWorkflow extends Action
{
    /**
     * @param \Magento\Framework\View\Element\UiComponentInterface[] $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        private readonly StartableWorkflows $startableWorkflows,
        private readonly UrlInterface $urlBuilder,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $components, $data);
    }

    /**
     * @inheritDoc
     */
    public function prepare()
    {
        foreach ($this->startableWorkflows->get((string) $this->getData('config/entityType')) as $id => $name) {
            $this->actions[] = [
                'type' => 'workflow_' . $id,
                'label' => $name,
                'url' => $this->urlBuilder->getUrl('mageos_workflows/execution/massStart', ['workflow_id' => $id]),
                'confirm' => [
                    'title' => __('Run a workflow'),
                    'message' => __('Run the workflow for each selected entry, up to 50?'),
                ],
                '__disableTmpl' => true,
            ];
        }
        if ($this->actions === null) {
            $this->setData('config', ['actionDisable' => true] + (array) $this->getData('config'));
        }
        parent::prepare();
    }
}
