<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lookup;

use MageOS\Workflows\Api\EntityLookupInterface;

/**
 * Record search and names per entity type. A type without a lookup has none.
 */
class EntityLookupPool
{
    public const DEFAULT_LIMIT = 20;
    public const MAX_LIMIT = 100;
    private const MAX_FOUND = 1000;

    /**
     * @param RecordAccess $access
     * @param array<string, EntityLookupInterface> $lookups entity type => lookup
     */
    public function __construct(
        private readonly RecordAccess $access,
        private readonly array $lookups = []
    ) {
        foreach ($this->lookups as $entityType => $lookup) {
            if (!$lookup instanceof EntityLookupInterface) {
                throw new \InvalidArgumentException(
                    sprintf('Entity lookup "%s" must implement %s', $entityType, EntityLookupInterface::class)
                );
            }
        }
    }

    /**
     * @return string[]
     */
    public function getEntityTypes(): array
    {
        return array_keys($this->lookups);
    }

    /**
     * Whether the current user can look up records of this type
     */
    public function has(string $entityType): bool
    {
        return isset($this->lookups[$entityType]) && $this->access->isAllowed($entityType);
    }

    /**
     * @return array<int, array{id: int, label: string}>
     */
    public function search(string $entityType, string $query, int $limit = self::DEFAULT_LIMIT): array
    {
        return $limit > 0 && $this->has($entityType)
            ? $this->lookups[$entityType]->search(trim($query), min($limit, self::MAX_LIMIT))
            : [];
    }

    /**
     * Records of every kind that match, for the search in the list of runs
     *
     * @return array<string, int[]> entity type => IDs
     */
    public function findIds(string $query): array
    {
        $query = trim($query);

        return $query === '' ? [] : array_filter(array_map(
            static fn (EntityLookupInterface $lookup): array => $lookup->findIds($query, self::MAX_FOUND),
            array_filter($this->lookups, [$this, 'has'], ARRAY_FILTER_USE_KEY)
        ));
    }

    /**
     * @return int[]
     */
    public function findIdsOf(string $entityType, string $query): array
    {
        $query = trim($query);

        return $query !== '' && $this->has($entityType)
            ? $this->lookups[$entityType]->findIds($query, self::MAX_FOUND)
            : [];
    }

    /**
     * @param int[] $ids
     * @return array<int, string>
     */
    public function getLabels(string $entityType, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids !== [] && $this->has($entityType) ? $this->lookups[$entityType]->getLabels($ids) : [];
    }
}
