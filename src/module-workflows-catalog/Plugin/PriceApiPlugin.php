<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Plugin;

use Magento\Catalog\Api\BasePriceStorageInterface;
use Magento\Catalog\Api\Data\BasePriceInterface;
use Magento\Catalog\Api\Data\PriceUpdateResultInterface;
use Magento\Catalog\Api\Data\SpecialPriceInterface;
use Magento\Catalog\Api\SpecialPriceStorageInterface;
use Magento\Catalog\Model\ResourceModel\Product;
use MageOS\WorkflowsCatalog\Model\Product\CustomerPrice;
use MageOS\WorkflowsCatalog\Model\Product\ProductChanges;

/**
 * Publishes the prices that an ERP sends to /V1/products/base-prices and /V1/products/special-price. They are
 * written without saving the products.
 */
class PriceApiPlugin
{
    public function __construct(
        private readonly ProductChanges $productChanges,
        private readonly Product $productResource
    ) {
    }

    /**
     * @param BasePriceStorageInterface|SpecialPriceStorageInterface $subject
     * @param callable $proceed
     * @param array<int, BasePriceInterface|SpecialPriceInterface> $prices
     * @return PriceUpdateResultInterface[]
     */
    public function aroundUpdate(object $subject, callable $proceed, array $prices): array
    {
        return $this->watch($proceed, $prices);
    }

    /**
     * @param SpecialPriceStorageInterface $subject
     * @param callable $proceed
     * @param SpecialPriceInterface[] $prices
     * @return PriceUpdateResultInterface[]
     */
    public function aroundDelete(SpecialPriceStorageInterface $subject, callable $proceed, array $prices): array
    {
        return $this->watch($proceed, $prices);
    }

    /**
     * @param callable $proceed
     * @param array<int, BasePriceInterface|SpecialPriceInterface> $prices
     * @return PriceUpdateResultInterface[]
     */
    private function watch(callable $proceed, array $prices): array
    {
        $skus = [];
        foreach ($prices as $price) {
            $skus[(int) $price->getStoreId()][] = (string) $price->getSku();
        }
        $before = [];
        foreach ($skus as $storeId => $skusOfStore) {
            $ids = array_map('intval', $this->productResource->getProductsIdsBySkus($skusOfStore));
            $before[$storeId] = $this->productChanges->read($ids, CustomerPrice::ATTRIBUTES, $storeId);
        }
        $result = $proceed($prices);

        foreach ($before as $storeId => $values) {
            $this->productChanges->publish($values, $storeId);
        }
        return $result;
    }
}
