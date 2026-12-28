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
 * Name of the workflow, linked to the editor, with a note about changes that aren't live yet.
 */
class EditorLink extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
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
            $item['editor_url'] = $this->editorUrl->get((int) $item['workflow_id']);
            $item['draft_note'] = $item['draft_url'] = '';
            if ((int) ($item['version'] ?? 0) === 0) {
                $item['draft_note'] = (string) __('Draft');
            } elseif (!empty($item['has_draft'])) {
                $item['draft_note'] = (string) __('Has changes that aren\'t live yet');
                $item['draft_url'] = $item['editor_url'];
            }
            $dataSource['data']['items'][$key] = $item;
        }
        return $dataSource;
    }
}
