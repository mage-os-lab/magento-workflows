<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Search\ConditionSql;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\RecordSource;

/**
 * Checks searches for real, finds the given records, and remembers what was asked
 */
class StubRecordSearch extends RecordSearch
{
    /** @var array<int, mixed> */
    public array $lastSearch = [];

    /** @var array<int, mixed> */
    public array $lastCount = [];

    /**
     * @param array<int, array<string, mixed>> $records
     */
    public function __construct(
        private readonly array $records = [],
        private readonly bool $isAllowed = true,
        private readonly ?int $total = null
    ) {
    }

    public function isAllowed(RecordSource $source): bool
    {
        return $this->isAllowed;
    }

    public function getProblem(RecordSource $source, string $conditions, string $sort = ''): ?string
    {
        try {
            (new ConditionSql(new StubTimezone()))->build(
                (array) json_decode($conditions, true),
                $source->getFields(),
                static fn (string $value): string => $value,
                static fn (string $table): string => $table,
                true
            );
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }
        return null;
    }

    public function find(
        RecordSource $source,
        string $conditions,
        string $sort = '',
        bool $isDescending = true,
        int $limit = self::DEFAULT_RECORDS,
        array $websiteIds = []
    ): array {
        $this->lastSearch = [$conditions, $sort, $isDescending, $limit, $websiteIds];
        return $this->records;
    }

    public function reload(RecordSource $source, array $ids): array
    {
        return array_intersect_key(array_column($this->records, null, 'entity_id'), array_flip($ids));
    }

    public function count(
        RecordSource $source,
        string $conditions,
        array $websiteIds = [],
        bool $isExact = false
    ): int {
        $this->lastCount = [$conditions, $websiteIds, $isExact];
        return $this->total ?? count($this->records);
    }

    public function getWorkflowWebsites(int $workflowId): array
    {
        return [$workflowId * 10];
    }
}
