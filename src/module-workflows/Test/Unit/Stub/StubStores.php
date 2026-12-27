<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;

/**
 * A shop with one website and the store views "English" (1) and "German" (2).
 */
class StubStores extends StubStoreManager
{
    private const NAMES = [0 => 'Admin', 1 => 'English', 2 => 'German'];

    private int $currentStoreId = 0;

    public function __construct(private readonly bool $single = false)
    {
    }

    public function hasSingleStore()
    {
        return $this->single;
    }

    public function setCurrentStore($store)
    {
        $this->currentStoreId = (int)$store;
    }

    public function getStore($storeId = null)
    {
        $storeId = (int)($storeId ?? $this->currentStoreId);
        if (!isset(self::NAMES[$storeId])) {
            throw NoSuchEntityException::singleField('store_id', $storeId);
        }
        return new DataObject([
            'id' => $storeId,
            'name' => self::NAMES[$storeId],
            'website_id' => min($storeId, 1),
            'base_url' => 'https://shop.test/' . ([2 => 'de/'][$storeId] ?? ''),
        ]);
    }

    public function getDefaultStoreView()
    {
        return $this->getStore(1);
    }

    public function getStores($withDefault = false, $codeKey = false)
    {
        return [1 => $this->getStore(1), 2 => $this->getStore(2)];
    }

    public function getWebsites($withDefault = false, $codeKey = false)
    {
        return [1 => new DataObject(['id' => 1, 'name' => 'Main'])];
    }
}
