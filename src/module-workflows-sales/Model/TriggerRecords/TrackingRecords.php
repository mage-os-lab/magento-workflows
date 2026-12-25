<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\DB\Select;

/**
 * Tracking numbers for sales.shipment.tracking_added
 */
class TrackingRecords extends AbstractOrderRecords
{
    protected function getSelect(): Select
    {
        return $this->select('sales_shipment_track', ['order_id', 'track_number', 'carrier_code', 'title'])
            ->joinLeft(
                ['shipment' => $this->resourceConnection->getTableName('sales_shipment', 'sales')],
                'shipment.entity_id = main.parent_id',
                ['shipment_increment_id' => 'increment_id']
            );
    }

    protected function getSearchFields(): array
    {
        return ['main.track_number'];
    }

    protected function getHint(array $row): string
    {
        return trim($row['title'] . ' ' . $row['track_number']);
    }

    protected function getPayload(array $row): array
    {
        return $this->pick($row, ['track_number', 'carrier_code', 'title', 'shipment_increment_id']);
    }
}
