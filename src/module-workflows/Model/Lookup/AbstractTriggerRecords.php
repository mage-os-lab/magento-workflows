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
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\TriggerRecordsInterface;

/**
 * Base for triggers whose data comes from one table, like invoices or reviews.
 */
abstract class AbstractTriggerRecords implements TriggerRecordsInterface
{
    public function __construct(
        protected readonly ResourceConnection $resourceConnection,
        private readonly TimezoneInterface $timezone,
        private readonly EntityLookupPool $lookupPool
    ) {
    }

    /**
     * From a table aliased "main", newest first
     */
    abstract protected function getSelect(): Select;

    /**
     * Type of the record the workflow runs for
     */
    abstract public function getRecordType(): string;

    /**
     * Column of "main" with the ID of the record the workflow runs for
     */
    abstract protected function getRecordField(): string;

    /**
     * @param array<string, mixed> $row
     */
    abstract protected function getHint(array $row): string;

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    abstract protected function getPayload(array $row): array;

    /**
     * Columns to search too, with the alias of their table
     *
     * @return string[]
     */
    protected function getSearchFields(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function search(string $query, int $limit): array
    {
        return $this->find($this->getSelect(), $query, $limit);
    }

    /**
     * @return array<int, array{id: int, hint: string|null, payload: array<string, mixed>|null}>
     */
    protected function find(Select $select, string $query, int $limit): array
    {
        $select->limit($limit);
        if ($query !== '') {
            $this->filter($select, $query);
        }

        return array_map(fn (array $row): array => [
            'id' => (int) $row[$this->getRecordField()],
            'hint' => $this->getHint($row),
            'payload' => $this->getPayload($row) ?: null,
        ], $this->getConnection()->fetchAll($select));
    }

    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    /**
     * A date from the database in the time zone and format of the shop
     */
    protected function formatDate(?string $date): string
    {
        return $date ? $this->timezone->formatDateTime(
            new \DateTime($date, new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT
        ) : '';
    }

    private function filter(Select $select, string $query): void
    {
        $connection = $this->getConnection();
        $where = [$connection->quoteInto(
            'main.' . $this->getRecordField() . ' IN (?)',
            $this->lookupPool->findIdsOf($this->getRecordType(), $query) ?: [0],
            \Zend_Db::INT_TYPE
        )];
        $like = '%' . addcslashes(ltrim($query, '#'), '%_\\') . '%';
        foreach ($this->getSearchFields() as $field) {
            $where[] = $connection->quoteInto($field . ' LIKE ?', $like);
        }
        // Finished SQL. A question mark in it was searched for.
        $select->where(implode(' OR ', $where), null, Select::TYPE_CONDITION);
    }
}
