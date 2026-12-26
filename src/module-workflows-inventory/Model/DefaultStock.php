<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model;

use Magento\Catalog\Model\Product;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\CatalogInventory\Model\Spi\StockStateProviderInterface;

/**
 * The stock of the default source, the only one in shops without inventory sources.
 */
class DefaultStock
{
    public function __construct(
        private readonly StockRegistryInterface $stockRegistry,
        private readonly StockStateProviderInterface $stockState,
        private readonly StockConfigurationInterface $stockConfiguration
    ) {
    }

    /**
     * False for configurable products and others that consist of products
     */
    public function hasQuantity(Product $product): bool
    {
        // @phpstan-ignore argument.type (the core docblock says int, it is a type code)
        return (bool)$this->stockConfiguration->isQty($product->getTypeId());
    }

    /**
     * @return array{qty: float, is_in_stock: bool}
     */
    public function get(Product $product): array
    {
        $item = $this->stockRegistry->getStockItem((int)$product->getId());
        return ['qty' => (float)$item->getQty(), 'is_in_stock' => (bool)$item->getIsInStock()];
    }

    /**
     * Whether Magento would sell the product with this quantity. Some can be ordered without stock.
     */
    public function isAvailable(Product $product, float $qty): bool
    {
        $item = clone $this->stockRegistry->getStockItem((int)$product->getId());
        return !$this->hasQuantity($product) || $this->stockState->verifyStock($item->setQty($qty));
    }

    /**
     * @throws \Exception
     */
    public function save(Product $product, float $qty, bool $isInStock): void
    {
        $item = $this->stockRegistry->getStockItem((int)$product->getId());
        $item->setQty($qty)->setIsInStock($isInStock);
        $this->stockRegistry->updateStockItemBySku((string)$product->getSku(), $item);
    }
}
