<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Catalog\Api;

interface BasePriceStorageInterface
{
    public function get(array $skus);

    public function update(array $prices);
}
