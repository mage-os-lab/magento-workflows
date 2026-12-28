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
use MageOS\Workflows\Model\PlainLanguageRenderer;

/**
 * What the workflow does in one sentence
 */
class PlainLanguage extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly PlainLanguageRenderer $renderer,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        $name = $this->getData('name');
        foreach ($dataSource['data']['items'] as &$item) {
            $item[$name] = $this->renderer->renderFromFields(
                (string) ($item['trigger_type'] ?? ''),
                (string) ($item['trigger_ref'] ?? ''),
                (string) ($item['entity_type'] ?? ''),
                isset($item['conditions_serialized']) ? (string) $item['conditions_serialized'] : null,
                (string) ($item['definition'] ?? ''),
                isset($item['fan_out']) && $item['fan_out'] !== '' ? (string) $item['fan_out'] : null,
                isset($item['aggregation']) && $item['aggregation'] !== '' ? (string) $item['aggregation'] : null
            );
            unset($item['definition'], $item['conditions_serialized'], $item['fan_out'], $item['aggregation']);
        }

        return $dataSource;
    }
}
