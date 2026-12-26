<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * Companies by name or email
 */
class CompanyLookup extends AbstractTableLookup
{
    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('company')],
            ['entity_id', 'name']
        );
    }

    protected function getIdField(): string
    {
        return 'entity_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $select->where('main.name LIKE ?', $this->contains($query))
            ->orWhere('main.email LIKE ?', $this->startsWith($query));
    }

    protected function getLabel(array $row): string
    {
        return (string) $row['name'];
    }
}
