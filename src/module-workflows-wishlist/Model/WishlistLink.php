<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Model;

use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The page where customers see their wish list. Without a session they log in first.
 */
class WishlistLink
{
    private const PATH = 'wishlist/';

    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param int $storeId 0 when the store view is gone
     */
    public function getUrl(int $storeId): string
    {
        /** @var Store|null $store */
        $store = $this->storeManager->getStores()[$storeId] ?? $this->storeManager->getDefaultStoreView();

        return $store === null ? '' : $store->getBaseUrl() . self::PATH;
    }
}
