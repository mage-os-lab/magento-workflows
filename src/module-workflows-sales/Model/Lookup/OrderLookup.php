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
 * Orders by number, email or customer name
 */
class OrderLookup extends AbstractTableLookup
{
    public function __construct(
        ResourceConnection $resourceConnection,
        private readonly ShopFormats $formats
    ) {
        parent::__construct($resourceConnection);
    }

    /**
     * Also by the SKU of an ordered product
     *
     * @inheritDoc
     */
    public function findIds(string $query, int $limit): array
    {
        $ids = parent::findIds($query, $limit);
        if (!str_contains($query, '@') && !str_starts_with($query, '#')) {
            $connection = $this->getConnection();
            array_push($ids, ...$connection->fetchCol(
                $connection->select()
                    ->distinct()
                    ->from($this->resourceConnection->getTableName('sales_order_item', 'sales'), 'order_id')
                    ->where('sku LIKE ?', $this->startsWith($query))
                    ->order('order_id DESC')
                    ->limit($limit)
            ));
        }
        return array_values(array_unique(array_map('intval', $ids)));
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('sales_order', 'sales')],
            ['entity_id', 'increment_id', 'customer_firstname', 'customer_lastname', 'customer_email', 'grand_total',
                'order_currency_code']
        );
    }

    protected function getIdField(): string
    {
        return 'entity_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $query = ltrim($query, '#');
        if (str_contains($query, '@')) {
            $select->where('main.customer_email LIKE ?', $this->startsWith($query));
            return;
        }
        $connection = $this->getConnection();
        $where = [$connection->quoteInto('main.increment_id LIKE ?', $this->contains($query))];
        if (!ctype_digit($query)) {
            $where[] = $connection->quoteInto('main.customer_email LIKE ?', $this->startsWith($query));
            $where[] = $connection->quoteInto(
                'CONCAT_WS(\' \', main.customer_firstname, main.customer_lastname) LIKE ?',
                $this->contains($query)
            );
        }
        $this->whereAny($select, $where);
    }

    protected function getLabel(array $row): string
    {
        $name = trim($row['customer_firstname'] . ' ' . $row['customer_lastname']) ?: (string) $row['customer_email'];

        return implode(', ', array_filter([
            '#' . $row['increment_id'],
            $name,
            $this->formats->get(0)->formatMoney((string) $row['grand_total'], $row['order_currency_code']),
        ]));
    }

    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection('sales');
    }
}
