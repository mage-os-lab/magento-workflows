<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lookup;

use MageOS\Workflows\Api\BatchStartCheckInterface;
use MageOS\Workflows\Api\ChecksStartInterface;
use MageOS\Workflows\Api\TriggerRecordsInterface;

/**
 * Records to test a workflow with, as its trigger would deliver them.
 */
class TriggerRecordsPool
{
    /**
     * @param EntityLookupPool $lookupPool
     * @param RecordAccess $access
     * @param array<string, TriggerRecordsInterface> $sources event => source
     * @param array<string, string> $resources event => permission to see what the source adds
     */
    public function __construct(
        private readonly EntityLookupPool $lookupPool,
        private readonly RecordAccess $access,
        private readonly array $sources = [],
        private readonly array $resources = []
    ) {
        foreach ($this->sources as $event => $source) {
            if (!$source instanceof TriggerRecordsInterface) {
                throw new \InvalidArgumentException(
                    sprintf('Trigger records "%s" must implement %s', $event, TriggerRecordsInterface::class)
                );
            }
        }
    }

    /**
     * @return array<int, array{id: int, label: string, hint: string|null, payload: array<string, mixed>|null}>
     */
    public function search(
        string $entityType,
        string $event,
        string $query,
        int $limit = EntityLookupPool::DEFAULT_LIMIT
    ): array {
        if ($limit < 1 || !$this->lookupPool->has($entityType)) {
            return [];
        }
        $query = trim($query);
        $limit = min($limit, EntityLookupPool::MAX_LIMIT);
        $source = $this->sources[$event] ?? null;
        $found = $source !== null && $source->getRecordType() === $entityType && $this->mayReadEvent($event)
            ? $source->search($query, $limit)
            : null;
        // Before the first invoice a test works with any order and example values
        if ($found === null || $found === [] && ($query === '' || $this->sources[$event]->search('', 1) === [])) {
            return array_map(
                static fn (array $item): array => $item + ['hint' => null, 'payload' => null],
                $this->lookupPool->search($entityType, $query, $limit)
            );
        }
        if ($found === []) {
            return $source instanceof ChecksStartInterface
                ? $this->findWithObstacle($source, $query, $limit)
                : [];
        }
        $labels = $this->lookupPool->getLabels($entityType, array_column($found, 'id'));
        $items = [];
        foreach ($found as $item) {
            // Without a label the record is gone, for example the product of an old review
            if (isset($labels[$item['id']])) {
                $items[] = [
                    'id' => $item['id'],
                    'label' => $labels[$item['id']],
                    'hint' => $item['hint'],
                    'payload' => $item['payload'],
                ];
            }
        }
        return $items;
    }

    /**
     * Somebody who looks for a canceled order reads why it isn't in the list
     *
     * @return array<int, array{id: int, label: string, hint: string, payload: null}>
     */
    private function findWithObstacle(ChecksStartInterface $source, string $query, int $limit): array
    {
        $records = $this->lookupPool->search($source->getRecordType(), $query, $limit);
        if ($records === []) {
            return [];
        }
        $reasons = $source instanceof BatchStartCheckInterface
            ? $source->getObstacles(array_column($records, 'id'))
            : null;
        $items = [];
        foreach ($records as $item) {
            $id = (int) $item['id'];
            $obstacle = $reasons === null ? $source->getObstacle($id) : ($reasons[$id] ?? null);
            if ($obstacle !== null) {
                $items[] = $item + ['hint' => $obstacle, 'payload' => null];
            }
        }
        return $items;
    }

    /**
     * Why the event wouldn't happen with this record, or null
     */
    public function getObstacle(string $event, int $entityId): ?string
    {
        $source = $this->sources[$event] ?? null;

        return $source instanceof ChecksStartInterface
            && $this->access->isAllowed($source->getRecordType())
            && $this->mayReadEvent($event)
            ? $source->getObstacle($entityId)
            : null;
    }

    /**
     * A saved test may include event values that require an additional permission.
     */
    public function mayReadEvent(string $event): bool
    {
        return !isset($this->resources[$event]) || $this->access->hasPermission($this->resources[$event]);
    }
}
