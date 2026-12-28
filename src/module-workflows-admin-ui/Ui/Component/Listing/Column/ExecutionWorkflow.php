<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * Name of the workflow a run belongs to, linked to the editor
 */
class ExecutionWorkflow extends Column
{
    /**
     * @param mixed[] $components
     * @param mixed[] $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly EditorUrl $editorUrl,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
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
            $name = $item['workflow_name'] ?? (string) __('Workflow %1', $item['workflow_id']);
            $isDeleted = !empty($item['is_deleted']);
            $dataSource['data']['items'][$key] = [
                $this->getData('name') => $isDeleted ? (string) __('%1 (deleted)', $name) : $name,
                'workflow_url' => $isDeleted ? '' : $this->editorUrl->get((int) $item['workflow_id']),
            ] + $item;
        }
        return $dataSource;
    }
}
