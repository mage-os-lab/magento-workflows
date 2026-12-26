<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Search;

use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;

/**
 * All categories with their path: "Men / Tops / Jackets"
 */
class CategoryOptions
{
    private const MAX_OPTIONS = 2000;

    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        $collection = $this->collectionFactory->create()
            ->addAttributeToSelect('name')
            ->addFieldToFilter('level', ['gt' => 0])
            ->setOrder('path', 'ASC')
            ->setPageSize(self::MAX_OPTIONS);
        $names = [];
        $options = [];
        foreach ($collection as $category) {
            $id = (string) $category->getId();
            $names[$id] = (string) $category->getName();
            $path = array_intersect_key($names, array_flip(explode('/', (string) $category->getPath())));
            $options[] = ['value' => $id, 'label' => implode(' / ', $path)];
        }
        return $options;
    }
}
