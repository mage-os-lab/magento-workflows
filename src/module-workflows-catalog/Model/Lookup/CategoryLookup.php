<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Lookup;

use Magento\Catalog\Model\Category;
use Magento\Catalog\Model\ResourceModel\Category\Collection;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Store\Model\Store;
use MageOS\Workflows\Api\EntityLookupInterface;

/**
 * Categories by name
 */
class CategoryLookup implements EntityLookupInterface
{
    public function __construct(
        private readonly CollectionFactory $collectionFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function search(string $query, int $limit): array
    {
        $collection = $this->getCollection()->setOrder('entity_id', 'DESC')->setPageSize($limit)->setCurPage(1);
        if ($query !== '') {
            $this->filter($collection, $query);
        }
        $items = [];
        /** @var Category $category */
        foreach ($collection->getItems() as $category) {
            $items[] = ['id' => (int) $category->getId(), 'label' => (string) $category->getData('name')];
        }
        return $items;
    }

    /**
     * @inheritDoc
     */
    public function findIds(string $query, int $limit): array
    {
        $collection = $this->getCollection();
        $this->filter($collection, $query);

        return array_map('intval', $collection->getAllIds($limit));
    }

    /**
     * @inheritDoc
     */
    public function getLabels(array $ids): array
    {
        $labels = [];
        /** @var Category $category */
        foreach ($this->getCollection()->addIdFilter($ids)->getItems() as $category) {
            $labels[(int) $category->getId()] = (string) $category->getData('name');
        }
        return $labels;
    }

    private function filter(Collection $collection, string $query): void
    {
        $collection->addAttributeToFilter('name', ['like' => '%' . addcslashes($query, '%_\\') . '%']);
    }

    /**
     * Without the invisible root of all categories
     */
    private function getCollection(): Collection
    {
        $collection = $this->collectionFactory->create();
        $collection->setStoreId(Store::DEFAULT_STORE_ID)
            ->addAttributeToSelect('name')
            ->addFieldToFilter('level', ['gt' => 0]);

        return $collection;
    }
}
