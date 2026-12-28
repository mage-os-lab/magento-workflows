<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Data;

/**
 * What is left of an order after a part of it was canceled, as in Magento's own order report.
 * An order canceled as a whole has its own state and isn't in the reports at all.
 */
class OrderAmounts
{
    public static function kept(string $amount, string $canceled): string
    {
        return "(COALESCE(main.$amount, 0) - COALESCE(main.$canceled, 0))";
    }

    /**
     * The discount is negative in the order, its canceled part isn't
     */
    public static function keptDiscount(): string
    {
        return '(ABS(COALESCE(main.base_discount_amount, 0)) - COALESCE(main.base_discount_canceled, 0))';
    }

    /**
     * The order itself doesn't know how many items were canceled. Canceling fills base_total_canceled, so the
     * lines are only read for these orders. A line below another one is a part of it.
     */
    public static function items(string $itemTable): string
    {
        return "(COALESCE(main.total_qty_ordered, 0) - IF(main.base_total_canceled IS NULL, 0, COALESCE("
            . "(SELECT SUM(line.qty_canceled) FROM $itemTable AS line"
            . ' WHERE line.order_id = main.entity_id AND line.parent_item_id IS NULL), 0)))';
    }
}
