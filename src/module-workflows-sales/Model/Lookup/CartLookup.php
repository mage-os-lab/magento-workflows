<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Lookup;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;
use MageOS\Workflows\Model\Text\ShopFormats;

/**
 * Carts by ID or email
 */
class CartLookup extends AbstractTableLookup
{
    public function __construct(
        ResourceConnection $resourceConnection,
        private readonly ShopFormats $formats
    ) {
        parent::__construct($resourceConnection);
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('quote', 'checkout')],
            ['entity_id', 'customer_email', 'grand_total', 'quote_currency_code']
        );
    }

    protected function getIdField(): string
    {
        return 'entity_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $query = ltrim($query, '#');
        if (ctype_digit($query)) {
            $select->where('main.entity_id = ?', (int) $query);
        } else {
            $select->where('main.customer_email LIKE ?', $this->startsWith($query));
        }
    }

    protected function getLabel(array $row): string
    {
        return implode(', ', [
            '#' . $row['entity_id'],
            $row['customer_email'] ?: (string) __('Guest'),
            $this->formats->get(0)->formatMoney((string) $row['grand_total'], $row['quote_currency_code']),
        ]);
    }

    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection('checkout');
    }
}
