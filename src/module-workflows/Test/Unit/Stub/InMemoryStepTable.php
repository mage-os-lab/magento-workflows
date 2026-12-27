<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\App\ResourceConnection;

/**
 * The step rows of one run. Answers the few queries the executor asks, so a
 * test can interrupt a run and start it again on the same rows.
 */
class InMemoryStepTable extends ResourceConnection
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public function __construct()
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return (string) $modelEntity;
    }

    public function select(): object
    {
        return new class {
            /** @var array<int, array{0: string, 1: mixed}> */
            public array $where = [];
            /** @var string[] */
            public array $columns = [];
            public bool $descending = false;

            public function from($table, $columns = []): self
            {
                $this->columns = (array) $columns;
                return $this;
            }

            public function where($condition, $value = null): self
            {
                $this->where[] = [$condition, $value];
                return $this;
            }

            public function order($order): self
            {
                $this->descending = str_ends_with($order, 'DESC');
                return $this;
            }

            public function limit($count): self
            {
                return $this;
            }
        };
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll($select): array
    {
        $found = array_values(array_filter(
            $this->rows,
            static fn (array $row): bool => self::matches($row, $select->where)
        ));
        usort($found, static fn (array $a, array $b): int => $a['iteration'] <=> $b['iteration']);
        $found = $select->descending ? array_reverse($found) : $found;
        return array_map(
            static fn (array $row): array => array_replace(
                array_fill_keys($select->columns, null),
                array_intersect_key($row, array_flip($select->columns))
            ),
            $found
        );
    }

    public function fetchOne($select): mixed
    {
        if ($select->columns === ['COUNT(*)']) {
            return count($this->fetchAll($select));
        }
        $row = $this->fetchAll($select)[0] ?? null;
        return $row === null ? false : reset($row);
    }

    public function fetchRow($select): array|false
    {
        return $this->fetchAll($select)[0] ?? false;
    }

    public function beginTransaction(): self
    {
        return $this;
    }

    public function commit(): self
    {
        return $this;
    }

    public function insert($table, array $bind): int
    {
        $this->rows[count($this->rows) + 1] = $bind + ['step_execution_id' => count($this->rows) + 1];
        return 1;
    }

    public function update($table, array $bind, $where = ''): int
    {
        $where = is_array($where) ? $where : [];
        if ($table === 'mageos_workflow_execution') {
            return 1;
        }
        $where = array_map(null, array_keys($where), $where);
        $affected = 0;
        foreach ($this->rows as $id => $row) {
            if (self::matches($row, $where)) {
                $this->rows[$id] = $bind + $row;
                $affected++;
            }
        }
        return $affected;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array{0: string, 1: mixed}> $where
     */
    private static function matches(array $row, array $where): bool
    {
        foreach ($where as [$condition, $value]) {
            [$column, $operator] = explode(' ', $condition, 2);
            $actual = $row[$column] ?? null;
            $matches = match ($operator) {
                '= ?' => $actual !== null && $actual == $value,
                'IN (?)' => in_array($actual, $value, true),
                'IS NULL' => $actual === null,
                'IS NOT NULL' => $actual !== null,
            };
            if (!$matches) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function row(string $stepKey, ?int $iteration = null, ?int $parent = null): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['step_key'] === $stepKey && $row['iteration'] === $iteration
                && ($row['parent_iteration'] ?? null) === $parent
            ) {
                return $row;
            }
        }
        return null;
    }
}
