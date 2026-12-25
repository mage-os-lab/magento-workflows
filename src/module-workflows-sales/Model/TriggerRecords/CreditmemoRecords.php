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
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Text\ShopFormats;

/**
 * Credit memos for sales.creditmemo.created
 */
class CreditmemoRecords extends AbstractOrderRecords
{
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly ShopFormats $formats
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    protected function getSelect(): Select
    {
        return $this->select('sales_creditmemo', [
            'entity_id', 'order_id', 'increment_id', 'grand_total', 'order_currency_code', 'created_at',
        ]);
    }

    protected function getSearchFields(): array
    {
        return ['main.increment_id'];
    }

    protected function getHint(array $row): string
    {
        return (string) __(
            'Credit memo #%1, %2',
            $row['increment_id'],
            $this->formats->get(0)->formatMoney((string) $row['grand_total'], $row['order_currency_code'])
        );
    }

    protected function getPayload(array $row): array
    {
        return ['creditmemo' => $this->pick($row, ['entity_id', 'increment_id', 'grand_total', 'created_at'])];
    }
}
