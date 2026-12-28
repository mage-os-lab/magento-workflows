<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\TriggerRecords;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;

/**
 * Base for triggers that run for an order and add something about it
 */
abstract class AbstractOrderRecords extends AbstractTriggerRecords
{
    public function getRecordType(): string
    {
        return 'sales_order';
    }

    protected function getRecordField(): string
    {
        return 'order_id';
    }

    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection('sales');
    }

    /**
     * @param string $table
     * @param array<int|string, string|\Zend_Db_Expr> $columns
     */
    protected function select(string $table, array $columns, string $idField = 'entity_id'): Select
    {
        return $this->getConnection()->select()
            ->from(['main' => $this->resourceConnection->getTableName($table, 'sales')], $columns)
            ->order('main.' . $idField . ' DESC');
    }

    /**
     * @param array<string, mixed> $row
     * @param string[] $fields
     * @return array<string, mixed>
     */
    protected function pick(array $row, array $fields): array
    {
        return array_intersect_key($row, array_flip($fields));
    }
}
