<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order\Invoice;

/**
 * Publishes sales.invoice.unpaid for invoices that are still open after a number of days, once per invoice
 * and number.
 */
class UnpaidInvoiceDetector
{
    public const EVENT_NAME = 'sales.invoice.unpaid';
    public const FLAG_TABLE = 'mageos_workflow_unpaid_invoice_flag';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly AgedRecords $agedRecords
    ) {
    }

    public function execute(): void
    {
        $this->agedRecords->publish(
            self::EVENT_NAME,
            86400,
            self::FLAG_TABLE,
            'invoice_id',
            $this->getInvoices(...),
            static fn (array $invoice, int $days): array => $invoice + [
                'days_unpaid' => intdiv(time() - (int) strtotime($invoice['created_at'] . ' UTC'), 86400),
                'days' => $days,
            ]
        );
    }

    private function getInvoices(string $from, string $to): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from(
                ['main' => $this->resourceConnection->getTableName('sales_invoice')],
                ['entity_id', 'order_id', 'store_id', 'increment_id', 'grand_total', 'created_at']
            )
            ->where('main.created_at >= ?', $from)
            ->where('main.created_at < ?', $to)
            ->where('main.state = ?', Invoice::STATE_OPEN);
    }
}
