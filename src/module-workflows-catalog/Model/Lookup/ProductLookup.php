<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Lookup;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Store\Model\Store;
use MageOS\Workflows\Api\EntityLookupInterface;

/**
 * Products by SKU or name
 */
class ProductLookup implements EntityLookupInterface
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
        /** @var Product $product */
        foreach ($collection->getItems() as $product) {
            $items[] = ['id' => (int) $product->getId(), 'label' => $this->getLabel($product)];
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
        /** @var Product $product */
        foreach ($this->getCollection()->addIdFilter($ids)->getItems() as $product) {
            $labels[(int) $product->getId()] = $this->getLabel($product);
        }
        return $labels;
    }

    private function filter(Collection $collection, string $query): void
    {
        $like = '%' . addcslashes($query, '%_\\') . '%';
        $collection->addAttributeToFilter([
            ['attribute' => 'sku', 'like' => $like],
            ['attribute' => 'name', 'like' => $like],
        ], null, 'left');
    }

    private function getCollection(): Collection
    {
        return $this->collectionFactory->create()->setStoreId(Store::DEFAULT_STORE_ID)->addAttributeToSelect('name');
    }

    private function getLabel(Product $product): string
    {
        return trim($product->getData('sku') . ', ' . $product->getData('name'), ', ');
    }
}
