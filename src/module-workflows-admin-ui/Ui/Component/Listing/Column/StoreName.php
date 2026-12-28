<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Component\Listing\Columns\Column;

/**
 * Name of the store view. A shop with a single one doesn't need the column.
 */
class StoreName extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly StoreManagerInterface $storeManager,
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
        if (count($this->storeManager->getStores()) < 2) {
            $this->setData('config', ['componentDisabled' => true] + (array) $this->getData('config'));
        }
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
        $stores = $this->storeManager->getStores(true);
        $name = $this->getData('name');
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $dataSource['data']['items'][$key][$name] = ($stores[(int) ($item[$name] ?? 0)] ?? null)?->getName() ?? '';
        }
        return $dataSource;
    }
}
