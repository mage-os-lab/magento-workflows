<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use MageOS\Workflows\Api\ChecksStartInterface;

/**
 * Whether the shop counts the pieces of a product. Only then its quantity can change or run low.
 */
class CountedProducts implements ChecksStartInterface
{
    public function getRecordType(): string
    {
        return 'catalog_product';
    }

    public function __construct(
        private readonly CollectionFactory $collectionFactory,
        private readonly StockConfigurationInterface $stockConfiguration,
        private readonly StockRegistryInterface $stockRegistry
    ) {
    }

    /**
     * Nothing to add to a product, so the usual list is shown
     *
     * @inheritDoc
     */
    public function search(string $query, int $limit): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getObstacle(int $entityId): ?string
    {
        $type = $this->collectionFactory->create()->addIdFilter($entityId)->getFirstItem()->getTypeId();

        return match (true) {
            $type === null => null,
            !$this->stockConfiguration->isQty($type) => (string) __(
                'This product has no quantity of its own, only its variants or parts have one.'
            ),
            !$this->stockRegistry->getStockItem($entityId)->getManageStock() => (string) __(
                'The stock of this product isn\'t counted ("Manage Stock" is off).'
            ),
            default => null,
        };
    }
}
