<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Search;

use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class ShipmentSource extends RecordSource
{
    public function __construct(
        private readonly SalesOptions $options
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Shipments');
    }

    public function getDescription(): string
    {
        return (string) __('Finds shipments, for example those of the last week.');
    }

    public function getRecordType(): string
    {
        return 'sales_shipment';
    }

    public function getTable(): string
    {
        return 'sales_shipment';
    }

    public function getConnectionName(): string
    {
        return 'sales';
    }

    public function getAclResource(): string
    {
        return 'Magento_Sales::shipment';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id'];
    }

    public function getFields(): array
    {
        return [
            'increment_id' => Field::text((string) __('Shipment Number'), 'main.increment_id'),
            'created_at' => Field::date((string) __('Shipping Date'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
            'total_qty' => Field::number((string) __('Number of Items'), 'main.total_qty'),
            'total_weight' => Field::number((string) __('Total Weight'), 'main.total_weight'),
            'track_number' => Field::related(
                (string) __('Tracking Number'),
                'main.entity_id',
                'sales_shipment_track',
                'parent_id',
                'track_number'
            ),
            'sku' => Field::related(
                (string) __('SKU of a Product in the Shipment'),
                'main.entity_id',
                'sales_shipment_item',
                'parent_id',
                'sku'
            ),
            'store_id' => Field::select((string) __('Store View'), 'main.store_id', $this->options->getStores(...)),
            'order_id' => Field::number((string) __('Order ID'), 'main.order_id'),
            'order_increment_id' => Field::text((string) __('Order Number'), 'orders.increment_id'),
            'order_status' => Field::select(
                (string) __('Order Status'),
                'orders.status',
                $this->options->getStatuses(...)
            ),
            'customer_id' => Field::number((string) __('Customer ID'), 'orders.customer_id'),
            'customer_email' => Field::text((string) __('Customer Email'), 'orders.customer_email'),
            'shipping_method' => Field::select(
                (string) __('Shipping Method'),
                'orders.shipping_method',
                $this->options->getShippingMethods(...)
            ),
        ];
    }

    public function getJoins(): array
    {
        return ['orders' => ['sales_order', 'orders.entity_id = main.order_id']];
    }
}
