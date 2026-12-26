<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model\Rule\Hydrator;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\ObjectManagerInterface;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;

/**
 * Conditions on the stock of a product:
 *
 *   - qty          quantity in the stock item
 *   - is_in_stock  its stock status, both as "Set Stock" writes them
 *   - salable_qty  what can still be sold, only with the inventory modules
 *
 * Nothing tells which website a condition is about, so salable_qty is the one of
 * the default stock. Without a value a field only matches "is not".
 *
 * @workflows-dependency-allowlist Magento\InventorySalesApi
 * @workflows-dependency-allowlist Magento\InventoryCatalogApi
 */
class ProductStockAggregateProvider implements AggregateProviderInterface
{
    /**
     * MSI interfaces, referenced as strings only (::class is a compile-time
     * literal that never autoloads) so this class stays loadable where MSI is
     * removed. Resolved through the object manager behind interface_exists().
     */
    private const SALABLE_QTY_INTERFACE = \Magento\InventorySalesApi\Api\GetProductSalableQtyInterface::class;
    private const DEFAULT_STOCK_INTERFACE = \Magento\InventoryCatalogApi\Api\DefaultStockProviderInterface::class;

    /**
     * Attribute code => [label, workflow input type]. salable_qty is always
     * advertised (metadata is MSI-independent); its VALUE is only present when
     * MSI is installed (see getAggregates()).
     */
    private const ATTRIBUTE_METADATA = [
        'qty' => ['label' => 'Stock: Quantity', 'input_type' => 'numeric'],
        'is_in_stock' => ['label' => 'Stock: In Stock', 'input_type' => 'boolean'],
        'salable_qty' => ['label' => 'Stock: Salable Quantity', 'input_type' => 'numeric'],
    ];

    public function __construct(
        private readonly StockRegistryInterface $stockRegistry,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ObjectManagerInterface $objectManager
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        return self::ATTRIBUTE_METADATA;
    }

    /**
     * @return array{qty?: float, is_in_stock?: bool, salable_qty?: float}
     */
    public function getAggregates(int $productId): array
    {
        $aggregates = [];

        try {
            $stockItem = $this->stockRegistry->getStockItem($productId);
            $aggregates['qty'] = (float) $stockItem->getQty();
            $aggregates['is_in_stock'] = (bool) $stockItem->getIsInStock();
        } catch (\Exception $e) {
            // No legacy stock item (or the registry is unavailable): omit both
            // so they fail toward false instead of reporting a misleading zero.
            unset($e);
        }

        $salableQty = $this->resolveSalableQty($productId);
        if ($salableQty !== null) {
            $aggregates['salable_qty'] = $salableQty;
        }

        return $aggregates;
    }

    /**
     * MSI salable qty for the default stock, or null when MSI is absent or the
     * lookup fails (absent => fail-toward-false). Interfaces resolved through
     * the object manager on purpose — see the class docblock.
     */
    private function resolveSalableQty(int $productId): ?float
    {
        if (!interface_exists(self::SALABLE_QTY_INTERFACE)) {
            return null;
        }

        try {
            $sku = (string) $this->productRepository->getById($productId)->getSku();
            $stockId = (int) $this->objectManager->get(self::DEFAULT_STOCK_INTERFACE)->getId();

            return (float) $this->objectManager->get(self::SALABLE_QTY_INTERFACE)->execute($sku, $stockId);
        } catch (\Throwable $e) {
            // Missing sku, not-salable product, or an MSI edge: treat as absent.
            unset($e);
            return null;
        }
    }
}
