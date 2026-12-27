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
use MageOS\Workflows\Api\ChecksStartInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Orders that are or can still be paid or shipped, for sales.order.paid and sales.order.shipped
 */
class OpenOrders extends AbstractOrderRecords implements ChecksStartInterface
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
        $row = $this->getConnection()->fetchRow(
            $this->select('sales_order', ['state', 'is_virtual'])->where('main.entity_id = ?', $entityId)
        );
        return match (true) {
            !$row => null,
            $row['state'] === Order::STATE_CANCELED => (string) __('This order was canceled.'),
            $this->isForShipping && $row['is_virtual'] => (string) __('There is nothing to ship in this order.'),
            default => null,
        };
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
