<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Ui\Component\Listing;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Tags\Model\RecordPermission;
use MageOS\Tags\Plugin\GridCollectionPlugin;

/**
 * How many orders, customers or products have the tag, with a link to them
 */
class UsesColumn extends Column
{
    private const LISTS = [
        'order' => 'sales/order/index',
        'customer' => 'customer/index/index',
        'product' => 'catalog/product/index',
    ];

    /**
     * @param \Magento\Framework\View\Element\UiComponentInterface[] $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly RecordPermission $permission,
        private readonly UrlInterface $urlBuilder,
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
        $name = (string) $this->getData('name');
        $type = (string) $this->getData('config/recordType');
        if (!$this->permission->canView($type)) {
            return $dataSource;
        }
        $url = $this->urlBuilder->getUrl(self::LISTS[$type]);
        foreach ($dataSource['data']['items'] ?? [] as $index => $item) {
            if ((int) $item[$name] > 0) {
                $dataSource['data']['items'][$index][$name . '_link'] = sprintf(
                    '%s?filters[%s]=[%d]',
                    $url,
                    GridCollectionPlugin::FIELD,
                    $item['tag_id']
                );
            }
        }
        return $dataSource;
    }
}
