<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Plugin;

use Magento\Catalog\Model\Product\Action;
use MageOS\WorkflowsCatalog\Model\Product\ProductChanges;

/**
 * Publishes what is changed in the product list ("Change status", "Update
 * attributes"). It writes the attributes without saving the products.
 */
class ProductMassUpdatePlugin
{
    public function __construct(
        private readonly ProductChanges $productChanges
    ) {
    }

    /**
     * @param Action $subject
     * @param callable $proceed
     * @param int[] $productIds
     * @param array<string, mixed> $attrData
     * @param int $storeId
     */
    public function aroundUpdateAttributes(
        Action $subject,
        callable $proceed,
        $productIds,
        $attrData,
        $storeId
    ): Action {
        return $this->productChanges->watch(
            array_map('intval', (array) $productIds),
            array_keys((array) $attrData),
            (int) $storeId,
            static fn () => $proceed($productIds, $attrData, $storeId)
        );
    }

    /**
     * @param Action $subject
     * @param mixed $result
     * @param int[] $productIds
     */
    public function afterUpdateWebsites(Action $subject, $result, $productIds): void
    {
        $this->productChanges->publishUpdated(array_map('intval', (array) $productIds));
    }
}
