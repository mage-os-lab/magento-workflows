<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use Magento\Eav\Model\Config as EavConfig;
use Magento\Framework\Api\Filter;
use Magento\Framework\Api\FilterBuilder;
use Magento\Framework\Api\Search\FilterGroup;
use Magento\Framework\Api\Search\FilterGroupBuilder;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;

/**
 * Turns the conditions of a scheduled workflow into database filters, so that
 * only records that can match are loaded.
 *
 * The filters only narrow the search: every record that matches the conditions
 * passes them, but not the other way round. What the database can't decide the
 * same way as the condition classes (values that aren't a column, "is not",
 * nested conditions) is left out, and the caller checks the conditions on
 * every record it gets.
 */
class ConditionToSearchCriteria
{
    private const EXACT = ['==' => 'eq', '()' => 'in'];
    private const RANGE = ['>=' => 'gteq', '<=' => 'lteq', '>' => 'gteq', '<' => 'lteq'];

    private const NUMERIC_TYPES = ['int', 'smallint', 'tinyint', 'bigint', 'decimal', 'float', 'double'];

    /** Date conditions compare whole days, e.g. "2026-01-15" or "-3 days" */
    private const DATE = '/^(\d{4}-\d\d-\d\d|[+-]\s*\d+\s+(minute|hour|day|week|month|year)s?)$/i';

    /**
     * @param array<string, string> $tables entity type => its main table (di.xml)
     * @param array<string, array<string, RecordIdFilterInterface>> $idFilters entity type => attribute => filter
     */
    public function __construct(
        private readonly FilterBuilder $filterBuilder,
        private readonly FilterGroupBuilder $filterGroupBuilder,
        private readonly ResourceConnection $resourceConnection,
        private readonly EavConfig $eavConfig,
        private readonly array $tables = [],
        private readonly array $idFilters = []
    ) {
    }

    /**
     * @return FilterGroup[]
     */
    public function getFilterGroups(?string $conditionsSerialized, string $entityType): array
    {
        $tree = json_decode((string) $conditionsSerialized, true);
        $conditions = is_array($tree) ? ($tree['conditions'] ?? null) : null;
        if (!is_array($conditions) || !($tree['value'] ?? true)) {
            return []; // no conditions, or "if none of these is true"
        }

        $filters = array_map(
            fn (mixed $condition): ?Filter => is_array($condition) ? $this->toFilter($condition, $entityType) : null,
            array_values($conditions)
        );
        if (($tree['aggregator'] ?? 'all') !== 'any') {
            return array_map(
                fn (Filter $filter): FilterGroup => $this->group([$filter]),
                array_values(array_filter($filters))
            );
        }

        // "Any": leaving one out would lose the records that only match this one
        return $filters === [] || in_array(null, $filters, true)
            ? []
            : [$this->group(array_filter($filters))];
    }

    public function hasColumn(string $entityType, string $column): bool
    {
        return $this->getColumnType($entityType, $column) !== null;
    }

    /**
     * @param Filter[] $filters
     */
    private function group(array $filters): FilterGroup
    {
        /** @var FilterGroup $group */
        $group = $this->filterGroupBuilder->setFilters($filters)->create();
        return $group;
    }

    /**
     * @param array<string, mixed> $condition
     */
    private function toFilter(array $condition, string $entityType): ?Filter
    {
        $attribute = $condition['attribute'] ?? null;
        $operator = $condition['operator'] ?? null;
        $value = $condition['value'] ?? null;
        if (isset($condition['conditions']) || !is_string($attribute) || !is_string($operator)
            || $value === null || $value === '' || $value === []
            || is_a((string) ($condition['type'] ?? ''), TriggerData::class, true) // a value of the run, not a column
            || (is_string($value) && str_contains($value, '{{')) // different for each record
        ) {
            return null;
        }
        $idFilter = $this->idFilters[$entityType][$attribute] ?? null;
        if ($idFilter !== null) {
            $ids = $idFilter->getRecordIds($operator, $value);
            return $ids === null
                ? null
                : $this->filterBuilder->setField('entity_id')->setValue($ids)->setConditionType('in')->create();
        }
        $type = $this->getColumnType($entityType, $attribute);
        if ($type === null) {
            return null;
        }

        $isDate = is_string($value) && preg_match(self::DATE, trim($value)) === 1;
        if (isset(self::RANGE[$operator])) {
            $condition = self::RANGE[$operator];
            if ($isDate) {
                $value = $condition === 'lteq' ? $this->toDay($value, 1) . ' 23:59:59' : $this->toDay($value, -1);
            } elseif (!is_numeric($value) || !in_array($type, self::NUMERIC_TYPES, true)) {
                return null; // text sorts differently in the database
            }
        } elseif (isset(self::EXACT[$operator]) && !$isDate) {
            $condition = self::EXACT[$operator];
            if ($condition === 'in') {
                $value = is_array($value) ? array_values($value) : array_map('trim', explode(',', (string) $value));
            } elseif (is_array($value)) {
                return null;
            }
        } else {
            return null;
        }

        return $this->filterBuilder
            ->setField($attribute)
            ->setValue($value)
            ->setConditionType($condition)
            ->create();
    }

    /**
     * The database has times in UTC, the conditions mean days in the shop. One
     * more day on each side is enough for every time zone.
     */
    private function toDay(string $value, int $moreDays): string
    {
        $value = (string) preg_replace('/^([+-])\s+/', '$1', trim($value));

        return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))
            ->modify(sprintf('%+d day', $moreDays))
            ->format('Y-m-d');
    }

    /**
     * Data type of a main table column or EAV attribute, null when there is none
     */
    private function getColumnType(string $entityType, string $code): ?string
    {
        if (!isset($this->tables[$entityType])) {
            return null;
        }
        $columns = $this->resourceConnection->getConnection()->describeTable(
            $this->resourceConnection->getTableName($this->tables[$entityType])
        );
        if (isset($columns[$code])) {
            return (string) $columns[$code]['DATA_TYPE'];
        }
        try {
            $attribute = $this->eavConfig->getAttribute($entityType, $code);
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            return null; // not an EAV entity
        }

        return $attribute && $attribute->getId() && $attribute->getBackendType() !== 'static'
            && $attribute->getFrontendInput() !== 'multiselect'
            ? (string) $attribute->getBackendType()
            : null;
    }
}
