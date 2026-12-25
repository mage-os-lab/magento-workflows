<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Catalog\Model\ResourceModel\Product;

/**
 * Standalone-runner shim.
 */
class Relation
{
    public function getRelationsByChildren(array $childrenIds): array
    {
        return [];
    }
}
