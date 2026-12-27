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
use Magento\Sales\Model\Order\Invoice;
use MageOS\Workflows\Api\BatchStartCheckInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Text\ShopFormats;

/**
 * Invoices for sales.invoice.*
 */
class InvoiceRecords extends AbstractOrderRecords implements BatchStartCheckInterface
{
    /**
     * @param ResourceConnection $resourceConnection
     * @param TimezoneInterface $timezone
     * @param EntityLookupPool $lookupPool
     * @param ShopFormats $formats
     * @param int $state only invoices in this state, 0 for all
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly ShopFormats $formats,
        private readonly int $state = 0
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    /**
     * New invoices and payments may still come, but one that is paid is never overdue
     *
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
        if ($this->state !== Invoice::STATE_OPEN || $entityIds === []) {
            return [];
        }
        $open = $this->select('sales_invoice', ['order_id'])
            ->reset(Select::ORDER)
            ->distinct()
            ->where('main.state = ?', Invoice::STATE_OPEN)
            ->where('main.order_id IN (?)', $entityIds);
        return array_fill_keys(
            array_diff($entityIds, $this->getConnection()->fetchCol($open)),
            (string) __('This order has no invoice that still has to be paid.')
        );
    }

    protected function getSelect(): Select
    {
        $select = $this->select('sales_invoice', [
            'entity_id', 'order_id', 'increment_id', 'state', 'grand_total', 'order_currency_code', 'created_at',
        ]);

        return $this->state > 0 ? $select->where('main.state = ?', $this->state) : $select;
    }

    protected function getSearchFields(): array
    {
        return ['main.increment_id'];
    }

    protected function getHint(array $row): string
    {
        return (string) __(
            'Invoice #%1, %2',
            $row['increment_id'],
            $this->formats->get(0)->formatMoney((string) $row['grand_total'], $row['order_currency_code'])
        );
    }

    protected function getPayload(array $row): array
    {
        $invoice = $this->pick($row, ['entity_id', 'increment_id', 'state', 'grand_total', 'created_at']);
        if ($this->state === Invoice::STATE_OPEN) {
            $invoice['days_unpaid'] = intdiv(max(0, time() - (int) strtotime($row['created_at'] . ' UTC')), 86400);
        }
        return ['invoice' => $invoice];
    }
}
