<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Suppression\PauseSwitch;

/**
 * On/off switch of a workflow. Grey while all workflows are paused.
 */
class StatusSwitch extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly AuthorizationInterface $authorization,
        private readonly PauseSwitch $pauseSwitch,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritDoc
     */
    public function prepare(): void
    {
        $config = $this->getData('config');
        $config['toggleUrl'] = $this->context->getUrl('mageos_workflows/workflow/toggle');
        $config['cancelRunsUrl'] = $this->context->getUrl('mageos_workflows/execution/cancelOpen');
        $config['applyUrl'] = $this->context->getUrl('mageos_workflows/workflow/apply');
        $config['isAllPaused'] = $this->pauseSwitch->isPaused();
        $config['canToggle'] = $this->authorization->isAllowed('MageOS_Workflows::enable');
        $this->setData('config', $config);
        parent::prepare();
    }

    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $status = (int) ($item['status'] ?? 0);
            // A trial run changes nothing, so turning the switch on makes it live
            $item['is_on'] = $status === WorkflowInterface::STATUS_ENABLED;
            $item['status_note'] = match ($status) {
                WorkflowInterface::STATUS_SHADOW => (string) __('Trial run, changes nothing'),
                WorkflowInterface::STATUS_SUSPENDED => (string) __('Off after errors'),
                default => '',
            };
            $dataSource['data']['items'][$key] = $item;
        }
        return $dataSource;
    }
}
