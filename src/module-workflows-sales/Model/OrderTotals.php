<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The lines below the products of an order. They always add up to the total.
 */
class OrderTotals
{
    /** Stores > Configuration > Sales > Tax > Orders, Invoices, Credit Memos: 1 = without tax, 2 = with tax, 3 = both */
    private const CONFIG_DISPLAY = 'tax/sales_display/subtotal';
    private const WITH_TAX = 2;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @param array<string, mixed> $order
     * @return array{subtotal: float, discount: ?float, shipping: ?float, tax: ?float, other_amount: ?float,
     *     total: float, included_tax: ?float} null for what the order doesn't have
     */
    public function get(array $order): array
    {
        $number = static fn (string $field): float => (float) ($order[$field] ?? 0);
        $withTax = [
            'subtotal' => $number('subtotal_incl_tax'),
            'discount' => $number('discount_amount'),
            'shipping' => $number('shipping_incl_tax'),
            'tax' => 0.0,
        ];
        $display = $this->scopeConfig->getValue(
            self::CONFIG_DISPLAY,
            ScopeInterface::SCOPE_STORE,
            $order['store_id'] ?? null
        );
        // With a discount before tax, prices with tax don't add up
        $isWithTax = (int) $display === self::WITH_TAX && $this->isSame(array_sum($withTax), $number('grand_total'));
        $lines = $isWithTax ? $withTax : [
            'subtotal' => $number('subtotal'),
            // Without the tax it saves
            'discount' => $number('discount_amount') + $number('discount_tax_compensation_amount'),
            'shipping' => $number('shipping_amount'),
            'tax' => $number('tax_amount'),
        ];
        // Gift cards, fees and whatever else extensions add
        $rest = $number('grand_total') - array_sum($lines);
        $orNothing = fn (float $amount): ?float => $this->isSame($amount, 0.0) ? null : round($amount, 4);

        return [
            'subtotal' => $lines['subtotal'],
            'discount' => $orNothing($lines['discount']),
            'shipping' => empty($order['is_virtual']) ? $lines['shipping'] : $orNothing($lines['shipping']),
            'tax' => $orNothing($lines['tax']),
            'other_amount' => $orNothing($rest),
            'total' => $number('grand_total'),
            'included_tax' => $isWithTax ? $orNothing($number('tax_amount')) : null,
        ];
    }

    private function isSame(float $one, float $other): bool
    {
        return abs($one - $other) < 0.005;
    }
}
