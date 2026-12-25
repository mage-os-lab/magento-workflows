<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lookup;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Api\EntityLookupInterface;

/**
 * Lookup over a flat table. Reads a few columns, never whole entities.
 */
abstract class AbstractTableLookup implements EntityLookupInterface
{
    public function __construct(
        protected readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Columns for the label, from a table aliased "main"
     */
    abstract protected function getSelect(): Select;

    /**
     * Name of the ID column
     */
    abstract protected function getIdField(): string;

    abstract protected function filter(Select $select, string $query): void;

    /**
     * @param array<string, mixed> $row
     */
    abstract protected function getLabel(array $row): string;

    /**
     * @inheritDoc
     */
    public function search(string $query, int $limit): array
    {
        $select = $this->getSelect()->order('main.' . $this->getIdField() . ' DESC')->limit($limit);
        if ($query !== '') {
            $this->filter($select, $query);
        }
        $items = [];
        foreach ($this->getConnection()->fetchAll($select) as $row) {
            $items[] = ['id' => (int) $row[$this->getIdField()], 'label' => $this->getLabel($row)];
        }
        return $items;
    }

    /**
     * @inheritDoc
     */
    public function findIds(string $query, int $limit): array
    {
        $idField = 'main.' . $this->getIdField();
        $select = $this->getSelect()->reset(Select::COLUMNS)->columns([$idField])
            ->order($idField . ' DESC')->limit($limit);
        $this->filter($select, $query);

        return array_map('intval', $this->getConnection()->fetchCol($select));
    }

    /**
     * @inheritDoc
     */
    public function getLabels(array $ids): array
    {
        $select = $this->getSelect()->where('main.' . $this->getIdField() . ' IN (?)', $ids, \Zend_Db::INT_TYPE);
        $labels = [];
        foreach ($this->getConnection()->fetchAll($select) as $row) {
            $labels[(int) $row[$this->getIdField()]] = $this->getLabel($row);
        }
        return $labels;
    }

    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    /**
     * @param Select $select
     * @param string[] $conditions finished SQL. A question mark in it was searched for.
     */
    protected function whereAny(Select $select, array $conditions): void
    {
        $select->where(implode(' OR ', $conditions), null, Select::TYPE_CONDITION);
    }

    /**
     * Matches the start of a value, so that an index can help
     */
    protected function startsWith(string $query): string
    {
        return addcslashes($query, '%_\\') . '%';
    }

    protected function contains(string $query): string
    {
        return '%' . $this->startsWith($query);
    }
}
