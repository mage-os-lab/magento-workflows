<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Model;

use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\WorkflowsSales\Model\OrderTotals;
use PHPUnit\Framework\TestCase;

class OrderTotalsTest extends TestCase
{
    /** 119 with 19% tax, 11.90 off, 5.95 shipping */
    private const ORDER = [
        'subtotal' => '100.0000', 'subtotal_incl_tax' => '119.0000', 'discount_amount' => '-11.9000',
        'discount_tax_compensation_amount' => '1.9000', 'shipping_amount' => '5.0000', 'shipping_incl_tax' => '5.9500',
        'tax_amount' => '18.0500', 'grand_total' => '113.0500',
    ];

    public function testTheLinesAddUp(): void
    {
        $this->assertSame([
            'subtotal' => 100.0, 'discount' => -10.0, 'shipping' => 5.0, 'tax' => 18.05, 'other_amount' => null,
            'total' => 113.05, 'included_tax' => null,
        ], $this->getTotals(self::ORDER));
        $this->assertSame([
            'subtotal' => 119.0, 'discount' => -11.9, 'shipping' => 5.95, 'tax' => null, 'other_amount' => null,
            'total' => 113.05, 'included_tax' => 18.05,
        ], $this->getTotals(self::ORDER, '2'));
    }

    public function testPricesWithTaxThatDoNotAddUpAreShownWithout(): void
    {
        // The discount was taken off before tax
        $totals = $this->getTotals(
            ['discount_amount' => '-10.0000', 'discount_tax_compensation_amount' => '0.0000'] + self::ORDER,
            '2'
        );
        $this->assertSame([100.0, 18.05, null], [$totals['subtotal'], $totals['tax'], $totals['included_tax']]);
    }

    public function testSaysWhatExtensionsAddedAndLeavesOutWhatIsMissing(): void
    {
        $this->assertSame([
            'subtotal' => 40.0, 'discount' => null, 'shipping' => null, 'tax' => null, 'other_amount' => -15.0,
            'total' => 25.0, 'included_tax' => null,
        ], $this->getTotals(['subtotal' => '40', 'grand_total' => '25', 'is_virtual' => '1']));
        $this->assertSame(0.0, $this->getTotals(['subtotal' => '40', 'grand_total' => '40'])['shipping']);
    }

    /**
     * @param array<string, string> $order
     * @return array<string, float|null>
     */
    private function getTotals(array $order, string $display = '1'): array
    {
        return (new OrderTotals(new StubScopeConfig(['tax/sales_display/subtotal' => $display])))->get($order);
    }
}
