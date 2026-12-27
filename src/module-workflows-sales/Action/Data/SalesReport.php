<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Data;

use Magento\Framework\DB\Select;

class SalesReport extends OrderReport
{
    public function getCode(): string
    {
        return 'data.sales_report';
    }

    public function getLabel(): string
    {
        return (string) __('Group Sales and Payments');
    }

    public function getDescription(): string
    {
        return (string) __('Compare sales, payments and refunds by day, store, customer or payment method.');
    }

    protected function groups(): array
    {
        return [
            'day' => (string) __('Day'),
            'month' => (string) __('Month'),
            'store' => (string) __('Store View'),
            'payment_method' => (string) __('Payment Method'),
            'shipping_country' => (string) __('Shipping Country'),
            'customer_group' => (string) __('Customer Group'),
            'customer' => (string) __('Customer ID'),
            'status' => (string) __('Order Status'),
        ];
    }

    protected function metrics(): array
    {
        return [
            'revenue' => (string) __('Revenue'),
            'after_refunds' => (string) __('Revenue after refunds'),
            'paid' => (string) __('Amount paid'),
            'refunded' => (string) __('Amount refunded'),
            'net_paid' => (string) __('Payments after refunds'),
            'orders' => (string) __('Orders'),
            'customers' => (string) __('Distinct registered customers'),
            'quantity' => (string) __('Items ordered'),
            'average' => (string) __('Average order value'),
        ];
    }

    protected function aggregate(Select $select, string $group, string $day, string $rate): array
    {
        $revenue = "COALESCE(main.base_grand_total, 0) * $rate";
        $paid = "COALESCE(main.base_total_paid, 0) * $rate";
        $refunds = "COALESCE(main.base_total_refunded, 0) * $rate";
        return [
            'group_key' => match ($group) {
                'day' => $day,
                'month' => "LEFT($day, 7)",
                'store' => 'COALESCE(main.store_id, 0)',
                'payment_method', 'shipping_country' => 'picked.dimension',
                'status' => "COALESCE(main.status, '')",
                'customer_group' => 'COALESCE(main.customer_group_id, 0)',
                'customer' => 'COALESCE(main.customer_id, 0)',
                default => throw new \InvalidArgumentException('Unknown report group'),
            },
            'orders' => 'COUNT(*)',
            'customers' => 'COUNT(DISTINCT main.customer_id)',
            'revenue' => "SUM($revenue)",
            'after_refunds' => "SUM($revenue - $refunds)",
            'paid' => "SUM($paid)",
            'refunded' => "SUM($refunds)",
            'net_paid' => "SUM($paid - $refunds)",
            'quantity' => 'SUM(main.total_qty_ordered)',
            'average' => "AVG($revenue)",
        ];
    }
}
