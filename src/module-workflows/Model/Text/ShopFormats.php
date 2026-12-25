<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Text;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The format of each store
 */
class ShopFormats
{
    private const LOCALE = 'general/locale/code';

    /** @var array<int, ShopFormat> */
    private array $formats = [];

    public function __construct(
        private readonly TimezoneInterface $timezone,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param int $storeId 0 for a run that belongs to no store
     */
    public function get(int $storeId): ShopFormat
    {
        return $this->formats[$storeId] ??= new ShopFormat(
            new \DateTimeZone((string) ($storeId > 0
                ? $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, (string) $storeId)
                : $this->timezone->getConfigTimezone()) ?: 'UTC'),
            (string) ($storeId > 0
                ? $this->scopeConfig->getValue(self::LOCALE, ScopeInterface::SCOPE_STORE, $storeId)
                : $this->scopeConfig->getValue(self::LOCALE)) ?: 'en_US',
            $this->getCurrency($storeId)
        );
    }

    /**
     * Whether an amount is in the same currency everywhere, so that nobody has to ask which one it is
     */
    public function hasOneCurrency(): bool
    {
        $codes = [];
        foreach ($this->storeManager->getStores() as $store) {
            $codes[] = $store instanceof Store ? $store->getAvailableCurrencyCodes() : [];
        }
        return count(array_unique(array_merge(...$codes))) < 2;
    }

    private function getCurrency(int $storeId): string
    {
        try {
            $store = $this->storeManager->getStore($storeId);
            $currency = $store instanceof Store ? $store->getBaseCurrencyCode() : null;
        } catch (NoSuchEntityException) {
            $currency = null; // the store was deleted while the run waited
        }
        return (string) ($currency ?: $this->scopeConfig->getValue('currency/options/base')) ?: 'USD';
    }
}
