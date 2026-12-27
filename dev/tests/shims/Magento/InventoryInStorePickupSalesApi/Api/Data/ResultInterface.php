<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\InventoryInStorePickupSalesApi\Api\Data;

interface ResultInterface
{
    public function isSuccessful(): bool;

    public function getErrors(): array;
}
