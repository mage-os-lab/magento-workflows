<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Whether a workflow runs for the website a change happened in
 */
class WebsiteScope
{
    /**
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * Without a store, or with store 0 (a change for all stores), it always does.
     *
     * @param int[] $websiteIds websites of the workflow, none means every website
     * @param int $storeId
     */
    public function contains(array $websiteIds, int $storeId): bool
    {
        if ($websiteIds === [] || $storeId === 0) {
            return true;
        }
        try {
            $websiteId = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
        } catch (NoSuchEntityException $e) {
            return true;
        }
        return in_array($websiteId, array_map('intval', $websiteIds), true);
    }
}
