<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * Customers by email or name
 */
class CustomerLookup extends AbstractTableLookup
{
    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('customer_entity')],
            ['entity_id', 'email', 'firstname', 'lastname']
        );
    }

    protected function getIdField(): string
    {
        return 'entity_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $connection = $this->getConnection();
        $where = [$connection->quoteInto('main.email LIKE ?', $this->startsWith($query))];
        if (!str_contains($query, '@')) {
            $where[] = $connection->quoteInto('main.lastname LIKE ?', $this->startsWith($query));
            $where[] = $connection->quoteInto(
                'CONCAT_WS(\' \', main.firstname, main.lastname) LIKE ?',
                $this->startsWith($query)
            );
        }
        $this->whereAny($select, $where);
    }

    protected function getLabel(array $row): string
    {
        return trim($row['firstname'] . ' ' . $row['lastname']) . ' (' . $row['email'] . ')';
    }
}
