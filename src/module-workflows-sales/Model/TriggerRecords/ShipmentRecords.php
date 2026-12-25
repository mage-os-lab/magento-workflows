<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\DB\Select;

/**
 * Shipments for sales.shipment.created
 */
class ShipmentRecords extends AbstractOrderRecords
{
    protected function getSelect(): Select
    {
        return $this->select('sales_shipment', [
            'entity_id', 'order_id', 'increment_id', 'total_qty', 'created_at',
        ]);
    }

    protected function getSearchFields(): array
    {
        return ['main.increment_id'];
    }

    protected function getHint(array $row): string
    {
        return (string) __('Shipment #%1, %2', $row['increment_id'], $this->formatDate($row['created_at']));
    }

    protected function getPayload(array $row): array
    {
        return ['shipment' => $this->pick($row, ['entity_id', 'increment_id', 'total_qty', 'created_at'])];
    }
}
