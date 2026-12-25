<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Text;

use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;

class ShopFormatsTest extends TestCase
{
    public function testAnAmountAloneIsEnoughOnlyWhenTheShopHasOneCurrency(): void
    {
        $this->assertTrue($this->shop(['EUR'], ['EUR'])->hasOneCurrency());
        $this->assertFalse($this->shop(['EUR'], ['CHF'])->hasOneCurrency());
        $this->assertFalse($this->shop(['EUR', 'USD'])->hasOneCurrency());
        $this->assertTrue($this->shop()->hasOneCurrency());
    }

    /**
     * @param string[] ...$currencies those of each store view
     */
    private function shop(array ...$currencies): ShopFormats
    {
        $stores = new class (array_map($this->store(...), $currencies)) extends StubStoreManager {
            /**
             * @param Store[] $stores
             */
            public function __construct(private readonly array $stores)
            {
            }

            public function getStores($withDefault = false, $codeKey = false)
            {
                return $this->stores;
            }
        };

        return new ShopFormats(new StubTimezone(), new StubScopeConfig(), $stores);
    }

    /**
     * @param string[] $currencies
     */
    private function store(array $currencies): Store
    {
        return new class ($currencies) extends Store {
            /**
             * @param string[] $currencies
             */
            public function __construct(private readonly array $currencies)
            {
            }

            public function getAvailableCurrencyCodes($skipBaseNotAllowed = false)
            {
                return $this->currencies;
            }
        };
    }
}
