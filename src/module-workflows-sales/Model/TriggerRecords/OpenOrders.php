<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\BatchStartCheckInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Orders that are or can still be paid or shipped, for sales.order.paid and sales.order.shipped
 */
class OpenOrders extends AbstractOrderRecords implements BatchStartCheckInterface
{
    /**
     * @param ResourceConnection $resourceConnection
     * @param TimezoneInterface $timezone
     * @param EntityLookupPool $lookupPool
     * @param bool $isForShipping leaves out orders without anything to ship
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly bool $isForShipping = false
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    /**
     * @inheritDoc
     */
    public function getObstacle(int $entityId): ?string
    {
        return $this->getObstacles([$entityId])[$entityId] ?? null;
    }

    /**
     * @inheritDoc
     */
    public function getObstacles(array $entityIds): array
    {
        if ($entityIds === []) {
            return [];
        }
        $select = $this->select('sales_order', ['entity_id', 'state', 'is_virtual'])
            ->where('main.entity_id IN (?)', $entityIds)
            ->reset(Select::ORDER);
        $reasons = [];
        foreach ($this->getConnection()->fetchAll($select) as $row) {
            if ($row['state'] === Order::STATE_CANCELED) {
                $reasons[(int) $row['entity_id']] = (string) __('This order was canceled.');
            } elseif ($this->isForShipping && $row['is_virtual']) {
                $reasons[(int) $row['entity_id']] = (string) __('There is nothing to ship in this order.');
            }
        }
        return $reasons;
    }

    protected function getSelect(): Select
    {
        $select = $this->select('sales_order', ['entity_id', 'created_at'])
            ->where('main.state <> ?', Order::STATE_CANCELED);

        return $this->isForShipping ? $select->where('COALESCE(main.is_virtual, 0) = 0') : $select;
    }

    protected function getRecordField(): string
    {
        return 'entity_id';
    }

    protected function getHint(array $row): string
    {
        return $this->formatDate($row['created_at']);
    }

    protected function getPayload(array $row): array
    {
        return [];
    }
}
