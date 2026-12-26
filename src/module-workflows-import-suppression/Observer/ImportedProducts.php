<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsImportSuppression\Observer;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogImportExport\Model\Import\Product;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\WorkflowsCatalog\Model\Product\CustomerPrice;
use MageOS\WorkflowsCatalog\Model\Product\ProductChanges;

/**
 * Publishes the products of an import, which writes them without saving models.
 * It works in bunches: the plugin reads the values before a bunch is written,
 * the observer compares them once it is done. While imports keep workflows
 * silent, EventPublisher::isUsed() says no and nothing is read.
 */
class ImportedProducts implements ObserverInterface
{
    /**
     * @var array<int, array<string, mixed>> product ID => SKU and values
     */
    private array $before = [];

    /**
     * @var int[]
     */
    private array $existing = [];

    /**
     * @var string[]
     */
    private array $newSkus = [];

    public function __construct(
        private readonly ProductChanges $productChanges,
        private readonly ProductResource $productResource
    ) {
    }

    /**
     * @param array<string, array<string, mixed>> $entityRowsIn new products
     * @param array<int, array<string, mixed>> $entityRowsUp existing products
     */
    public function beforeSaveProductEntity(Product $subject, array $entityRowsIn, array $entityRowsUp): void
    {
        $this->newSkus = array_map('strval', array_column($entityRowsIn, 'sku'));
        $this->existing = $this->getProductIds($entityRowsUp);
        $this->before = $this->productChanges->read($this->existing, ['status', ...CustomerPrice::ATTRIBUTES], 0);
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $created = $this->newSkus === []
            ? []
            : array_map('intval', array_values($this->productResource->getProductsIdsBySkus($this->newSkus)));
        $this->productChanges->publishCreated($created);
        $this->productChanges->publish($this->before, 0, [...$created, ...$this->existing]);
        $this->newSkus = $this->existing = $this->before = [];
    }

    /**
     * Adobe Commerce names existing products by row_id, one for each version of a product
     *
     * @param array<int, array<string, mixed>> $rows
     * @return int[]
     */
    private function getProductIds(array $rows): array
    {
        $field = (string) $this->productResource->getLinkField();
        $ids = array_unique(array_column($rows, $field));
        if ($ids !== [] && $field !== $this->productResource->getEntityIdField()) {
            $connection = $this->productResource->getConnection();
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($this->productResource->getEntityTable(), ['entity_id'])
                    ->where($field . ' IN (?)', $ids)
            );
        }
        return array_map('intval', $ids);
    }
}
