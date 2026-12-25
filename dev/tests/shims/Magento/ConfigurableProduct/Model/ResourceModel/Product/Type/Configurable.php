<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\ConfigurableProduct\Model\ResourceModel\Product\Type;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class Configurable
{
    public function saveProducts($mainProduct, array $productIds)
    {
        return $this;
    }

    public function getChildrenIds($parentId, $required = true)
    {
        return [0 => []];
    }
}
