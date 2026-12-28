<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Model;

use MageOS\Workflows\Model\Trigger\TriggerPayload;

/**
 * Nothing from an event is saved by default. Keep the record reference
 * and a few typed business values that make a replay useful. Never copy a
 * free-text field, an arbitrary array or a document wholesale.
 */
class EventSample
{
    private const NUMBERS = [
        'grand_total', 'subtotal', 'discount_amount', 'shipping_amount', 'total_paid', 'total_due',
        'total_qty_ordered', 'items_qty', 'items_count', 'from_group_id', 'to_group_id',
        'from_price', 'to_price', 'from_regular_price', 'to_regular_price', 'price', 'special_price',
        'qty', 'source_qty', 'salable_qty', 'threshold', 'is_in_stock', 'is_active', 'customer_is_guest',
        'invoice.grand_total', 'creditmemo.grand_total', 'shipment.total_qty',
    ];

    /**
     * @param array<string, mixed> $data
     * @return array{record: int, values: array<string, string>}|null
     */
    public static function read(array $data): ?array
    {
        // Customers, products and pages come with an "id", as in Dispatcher
        $id = $data['entity_id'] ?? $data['id'] ?? null;
        if (!empty($data[TriggerPayload::KEY_DELETED])
            || (!is_int($id) && (!is_string($id) || !ctype_digit($id))) || (int) $id <= 0
        ) {
            return null;
        }
        $values = [];
        foreach (self::NUMBERS as $name) {
            $value = $data;
            foreach (explode('.', $name) as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            if (is_bool($value)) {
                $value = (int) $value;
            }
            if (is_numeric($value) && preg_match('/\A-?[0-9]{1,16}(?:\.[0-9]{1,12})?\z/', (string) $value)) {
                $values[$name] = (string) $value;
            }
        }
        foreach (['status', 'from_status', 'to_status', 'order_currency_code'] as $name) {
            $value = $data[$name] ?? null;
            if (is_scalar($value) && preg_match('/\A[a-z0-9_-]{1,40}\z/i', (string) $value)) {
                $values[$name] = (string) $value;
            }
        }
        return ['record' => (int) $id, 'values' => $values];
    }
}
