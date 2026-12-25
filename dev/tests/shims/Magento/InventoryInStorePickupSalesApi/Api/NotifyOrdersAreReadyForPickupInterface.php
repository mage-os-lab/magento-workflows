<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\InventoryInStorePickupSalesApi\Api;

use Magento\InventoryInStorePickupSalesApi\Api\Data\ResultInterface;

interface NotifyOrdersAreReadyForPickupInterface
{
    /**
     * @param int[] $orderIds
     */
    public function execute(array $orderIds): ResultInterface;
}
