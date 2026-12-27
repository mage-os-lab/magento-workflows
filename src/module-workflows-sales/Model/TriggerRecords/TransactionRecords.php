<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\DB\Select;

/**
 * Payment transactions for sales.payment.transaction_created
 */
class TransactionRecords extends AbstractOrderRecords
{
    protected function getSelect(): Select
    {
        return $this->select(
            'sales_payment_transaction',
            ['order_id', 'txn_id', 'parent_txn_id', 'txn_type', 'is_closed'],
            'transaction_id'
        );
    }

    protected function getSearchFields(): array
    {
        return ['main.txn_id'];
    }

    protected function getHint(array $row): string
    {
        return $row['txn_type'] . ' ' . $row['txn_id'];
    }

    protected function getPayload(array $row): array
    {
        return ['transaction' => $this->pick($row, ['txn_id', 'parent_txn_id', 'txn_type', 'is_closed'])];
    }
}
