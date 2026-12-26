<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCms\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * CMS pages or blocks by title, URL key or identifier
 */
class ContentLookup extends AbstractTableLookup
{
    /**
     * @param ResourceConnection $resourceConnection
     * @param string $table
     * @param string $idField
     */
    public function __construct(
        ResourceConnection $resourceConnection,
        private readonly string $table,
        private readonly string $idField
    ) {
        parent::__construct($resourceConnection);
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName($this->table)],
            [$this->idField, 'title', 'identifier']
        );
    }

    protected function getIdField(): string
    {
        return $this->idField;
    }

    protected function filter(Select $select, string $query): void
    {
        $connection = $this->getConnection();
        $this->whereAny($select, [
            $connection->quoteInto('main.title LIKE ?', $this->contains($query)),
            $connection->quoteInto('main.identifier LIKE ?', $this->contains($query)),
        ]);
    }

    protected function getLabel(array $row): string
    {
        return $row['title'] . ' (' . $row['identifier'] . ')';
    }
}
