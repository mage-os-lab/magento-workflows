<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Data;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Report\ReportQuery;

class ProductReport extends OrderReport
{
    public function getCode(): string
    {
        return 'data.product_report';
    }

    public function getLabel(): string
    {
        return (string) __('Group Ordered Products');
    }

    public function getDescription(): string
    {
        return (string) __('Rank products by the quantities ordered, shipped or refunded and the value of their order lines.');
    }

    protected function queryLanguage(): ReportQuery
    {
        return new ReportQuery(
            ['products'],
            $this->groups(),
            $this->metrics(),
            ['quantity_ordered' => 'quantity', 'quantity_shipped' => 'shipped'],
            self::QUERY_FILTERS
        );
    }

    protected function groups(): array
    {
        return [
            'sku' => (string) __('SKU'),
            'product_type' => (string) __('Product Type'),
            'day' => (string) __('Day'),
            'store' => (string) __('Store View'),
        ];
    }

    protected function metrics(): array
    {
        return [
            'quantity' => (string) __('Quantity ordered'),
            'shipped' => (string) __('Quantity shipped'),
            'returned' => (string) __('Quantity refunded'),
            'canceled' => (string) __('Quantity canceled'),
            'subtotal' => (string) __('Line subtotal before discounts and tax'),
            'orders' => (string) __('Orders'),
            'customers' => (string) __('Distinct registered customers'),
        ];
    }

    protected function aggregate(Select $select, string $group, string $day, string $rate): array
    {
        $select->joinInner(
            ['line' => $this->table('sales_order_item')],
            'line.order_id = main.entity_id AND line.parent_item_id IS NULL',
            []
        );
        return [
            'group_key' => match ($group) {
                'all' => "'all'",
                'sku' => "COALESCE(line.sku, '')",
                'product_type' => "COALESCE(line.product_type, '')",
                'day' => $day,
                'store' => 'COALESCE(main.store_id, 0)',
                default => throw new \InvalidArgumentException('Unknown report group'),
            },
            'orders' => 'COUNT(DISTINCT main.entity_id)',
            'customers' => 'COUNT(DISTINCT main.customer_id)',
            'quantity' => 'SUM(line.qty_ordered)',
            'shipped' => 'SUM(line.qty_shipped)',
            'returned' => 'SUM(line.qty_refunded)',
            'canceled' => 'SUM(line.qty_canceled)',
            'subtotal' => "SUM(COALESCE(line.base_row_total, 0) * $rate)",
        ];
    }
}
