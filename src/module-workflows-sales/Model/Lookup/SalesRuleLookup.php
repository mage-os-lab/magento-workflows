<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * Cart price rules by name
 */
class SalesRuleLookup extends AbstractTableLookup
{
    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('salesrule')],
            ['rule_id', 'name']
        );
    }

    protected function getIdField(): string
    {
        return 'rule_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $select->where('main.name LIKE ?', $this->contains($query));
    }

    protected function getLabel(array $row): string
    {
        return (string) $row['name'];
    }
}
