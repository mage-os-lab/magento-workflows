<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;

/**
 * Runs a change the way the admin does for "All store views" or one of them.
 *
 * Magento's repositories save into the current store view. In a queue consumer
 * that is the default one, so saving a product or category there gives this
 * store view its own copy of every value, and later changes in the admin no
 * longer show up in the shop.
 */
class AdminScope
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly EntityCacheCleaner $entityCacheCleaner
    ) {
    }

    /**
     * @template T
     * @param callable(): T $change
     * @param int $storeId
     * @return T
     */
    public function run(callable $change, int $storeId = 0): mixed
    {
        $currentStoreId = (int)$this->storeManager->getStore()->getId();
        // An entity loaded for one store view must not be saved for another
        $this->entityCacheCleaner->clean();
        $this->storeManager->setCurrentStore($storeId);
        try {
            return $change();
        } finally {
            $this->storeManager->setCurrentStore($currentStoreId);
            $this->entityCacheCleaner->clean();
        }
    }
}
