<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;

/**
 * The store whose clock a schedule follows: the default store of the first
 * website the workflow belongs to, or of the shop.
 */
class ScheduleStore
{
    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @param int[] $websiteIds
     */
    public function getStoreId(array $websiteIds): int
    {
        foreach ($websiteIds as $websiteId) {
            try {
                /** @var Website $website */
                $website = $this->storeManager->getWebsite((int) $websiteId);
                $store = $website->getDefaultStore();
            } catch (\Magento\Framework\Exception\LocalizedException $e) {
                continue; // deleted website
            }
            if ($store !== null && (int) $store->getId() > 0) {
                return (int) $store->getId();
            }
        }
        return 0;
    }

    /**
     * @param int[] $websiteIds
     */
    public function getTimezone(array $websiteIds): \DateTimeZone
    {
        $storeId = $this->getStoreId($websiteIds);
        $code = $storeId > 0
            ? $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, (string) $storeId)
            : $this->timezone->getConfigTimezone();
        try {
            return new \DateTimeZone((string) $code);
        } catch (\Exception $e) {
            return new \DateTimeZone('UTC');
        }
    }
}
