<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\App\ResourceConnection;

/**
 * Answers reads from a list, in order, and records every write.
 */
class RecordingResourceConnection extends ResourceConnection
{
    /** @var array<int, mixed> what the fetch methods return next */
    public array $answers = [];

    /** @var array<int, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> table, data, where */
    public array $updates = [];

    /** @var int[] affected rows of the next updates, 1 by default */
    public array $affected = [];

    public function __construct()
    {
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return (string) $modelEntity;
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return new class ($this) {
            public function __construct(private readonly RecordingResourceConnection $resource)
            {
            }

            public function select(): object
            {
                return new class () {
                    /**
                     * @param mixed[] $arguments
                     */
                    public function __call(string $name, array $arguments): self
                    {
                        return $this;
                    }
                };
            }

            public function fetchRow(): mixed
            {
                return array_shift($this->resource->answers) ?? false;
            }

            public function fetchOne(): mixed
            {
                return array_shift($this->resource->answers) ?? false;
            }

            /**
             * @return mixed[]
             */
            public function fetchPairs(): array
            {
                return array_shift($this->resource->answers) ?? [];
            }

            /**
             * @return mixed[]
             */
            public function fetchAll(): array
            {
                return array_shift($this->resource->answers) ?? [];
            }

            /**
             * @return mixed[]
             */
            public function fetchCol(): array
            {
                return array_shift($this->resource->answers) ?? [];
            }

            public function beginTransaction(): self
            {
                return $this;
            }

            public function commit(): self
            {
                return $this;
            }

            public function rollBack(): self
            {
                return $this;
            }

            /**
             * @param array<string, mixed> $data
             * @param string[] $fields
             */
            public function insertOnDuplicate(string $table, array $data, array $fields = []): int
            {
                return 1;
            }

            public function quoteInto(string $text, mixed $value): string
            {
                return str_replace('?', "'" . $value . "'", $text);
            }

            /**
             * @param array<string, mixed> $data
             * @param array<string, mixed> $where
             */
            public function update(string $table, array $data, array $where): int
            {
                $this->resource->updates[] = [$table, $data, $where];
                return array_shift($this->resource->affected) ?? 1;
            }
        };
    }
}
