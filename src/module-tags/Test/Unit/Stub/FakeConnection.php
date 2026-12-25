<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Stub;

use Magento\Framework\App\ResourceConnection;

/**
 * Database with some records, and FakeTag as the storage for their tags
 */
class FakeConnection extends ResourceConnection
{
    /** @var string[] */
    public array $log = [];

    public bool $isBroken = false;

    /** @var int[] */
    private array $asked = [];

    private string $table = '';

    /**
     * @param int[] $records those that exist
     */
    public function __construct(private readonly FakeTag $tag, private readonly array $records)
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return $modelEntity;
    }

    public function beginTransaction(): void
    {
        $this->log[] = 'begin';
    }

    public function commit(): void
    {
        $this->log[] = 'commit';
    }

    public function rollBack(): void
    {
        $this->log[] = 'rollback';
    }

    public function select(): self
    {
        return $this;
    }

    public function from(string $table, array $columns): self
    {
        $this->table = $table;
        return $this;
    }

    public function where(string $condition, array $ids): self
    {
        $this->asked = $ids;
        return $this;
    }

    public function order(string $column): self
    {
        return $this;
    }

    public function forUpdate(bool $flag = true): self
    {
        if ($flag) {
            $this->log[] = 'lock ' . $this->table;
        }
        return $this;
    }

    /**
     * @return string[]
     */
    public function fetchCol(): array
    {
        return array_map('strval', array_values(array_intersect($this->asked, $this->records)));
    }

    public function insertOnDuplicate(string $table, array $rows): void
    {
        if ($this->isBroken) {
            throw new \RuntimeException('Lost connection');
        }
        foreach ($rows as $row) {
            $this->tag->links[$row['entity_id']][] = $row['tag_id'];
        }
    }

    public function delete(string $table, array $where): void
    {
        foreach ($where['entity_id IN (?)'] as $recordId) {
            $this->tag->links[$recordId] = array_diff($this->tag->links[$recordId], [$where['tag_id = ?']]);
        }
    }
}
