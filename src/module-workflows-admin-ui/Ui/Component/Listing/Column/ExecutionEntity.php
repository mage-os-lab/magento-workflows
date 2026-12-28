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
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;

/**
 * The order, customer or product of a run, linked to its page.
 */
class ExecutionEntity extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly RecordLinks $recordLinks,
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
        $items = $dataSource['data']['items'] ?? [];
        $links = $this->recordLinks->get($items);
        foreach ($items as $key => $item) {
            $link = $links[(int) $item['execution_id']];
            $dataSource['data']['items'][$key][$this->getData('name')] = $link['label'];
            $dataSource['data']['items'][$key]['record_url'] = $link['url'];
        }
        return $dataSource;
    }
}
