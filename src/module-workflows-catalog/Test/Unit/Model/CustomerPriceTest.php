<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Model;

use MageOS\WorkflowsCatalog\Model\Product\CustomerPrice;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\SaleFixture;
use PHPUnit\Framework\TestCase;

class CustomerPriceTest extends TestCase
{
    private CustomerPrice $price;

    public function setUp(): void
    {
        $this->price = SaleFixture::customerPrice();
    }

    public function testASpecialPriceCountsWhileItIsValid(): void
    {
        $this->assertSame(45.0, $this->getSalePrice('60', '45.000000', '2026-12-24 00:00:00', null));
        $this->assertSame(45.0, $this->getSalePrice('60', '45', null, '2026-12-24 00:00:00'));
        $this->assertNull($this->getSalePrice('60', '45', '2026-12-25 00:00:00', null), 'It begins tomorrow');
        $this->assertNull($this->getSalePrice('60', '45', null, '2026-12-23 00:00:00'), 'It is over');
        $this->assertNull($this->getSalePrice('60', '70', null, null), 'Nobody pays more in a sale');
        $this->assertNull($this->getSalePrice('60', '', null, null));
        $this->assertNull($this->getSalePrice(null, '45', null, null), 'Variants have their own prices');
        $this->assertSame(48.0, $this->getSalePrice('60', '80', null, null, 'bundle'), 'There it is 80 percent');
    }

    public function testAChangeSaysWhatCustomersPay(): void
    {
        $plain = $this->values('60', null);
        $sale = $this->values('60', '45');
        $change = $this->price->getChange($plain, $sale, 0);
        $this->assertSame(
            ['from_price' => 60.0, 'to_price' => 45.0, 'from_regular_price' => 60.0, 'to_regular_price' => 60.0],
            $change
        );
        $this->assertSame([45.0, 60.0], $this->getPair($sale, $plain), 'The special price was removed');
        $this->assertSame([45.0, 40.0], $this->getPair($sale, $this->values('60', '40')));
        $this->assertSame([60.0, 50.0], $this->getPair($plain, $this->values('50', null)));
        $this->assertSame([45.0, 45.0], $this->getPair($sale, $this->values('70', '45')), 'Only the price behind it');
        $this->assertNull($this->price->getChange($plain, $this->values('60.0000', '45', '2026-12-31'), 0));
        $this->assertNull($this->price->getChange($sale, $sale, 0));
        $this->assertNull($this->price->getChange($this->values(null, null), $plain, 0), 'It had no price');
    }

    /**
     * @return float[]
     */
    private function getPair(array $before, array $after): array
    {
        $change = $this->price->getChange($before, $after, 0);

        return [$change['from_price'], $change['to_price']];
    }

    private function getSalePrice(
        ?string $price,
        ?string $special,
        ?string $from,
        ?string $to,
        string $type = 'simple'
    ): ?float {
        return $this->price->getSalePrice(['type_id' => $type] + $this->values($price, $special, $from, $to), 0);
    }

    /**
     * @return array<string, string|null>
     */
    private function values(?string $price, ?string $special, ?string $from = null, ?string $to = null): array
    {
        return ['price' => $price, 'special_price' => $special, 'special_from_date' => $from, 'special_to_date' => $to];
    }
}
