<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\ManagerInterface;
use MageOS\Tags\Model\ResourceModel\Tag;

/**
 * Adds and removes tags, for one record or for many. The only place that does.
 *
 * What really changed goes out as the event "mageos_tags_changed" with
 *   type:    order, customer or product
 *   added:   [record ID => [names]]
 *   removed: [record ID => [names]]
 */
class TagWriter
{
    public const EVENT = 'mageos_tags_changed';

    /** More would make the pages and lists useless */
    public const MAX_TAGS = 100;

    /** Records per transaction */
    private const BATCH = 500;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Tag $tag,
        private readonly ManagerInterface $eventManager
    ) {
    }

    /**
     * @param int[] $recordIds
     * @param array<int|string, string> $add key => name from TagNames
     * @param array<int|string, string>|null $remove the same, or null for every tag that isn't in $add
     * @return array{changed: int[], missing: int[], full: int[]} IDs of the records. A full one can't
     *     take all of the tags, so it stays as it is.
     */
    public function change(RecordType $type, array $recordIds, array $add, ?array $remove = []): array
    {
        $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
        sort($recordIds);
        $result = ['changed' => [], 'missing' => [], 'full' => []];
        if (count($add) > self::MAX_TAGS) {
            return ['full' => $recordIds] + $result;
        }
        $names = $add;
        $add = $this->tag->find($names);
        $remove = $remove === null ? null : $this->tag->find($remove);
        $unknown = count($names) - count($add);
        if ($unknown > 0 && $this->canAnyTake($type, $recordIds, $add, $remove, $unknown)) {
            $add = $this->tag->findOrCreate($names);
            $unknown = 0;
        }
        foreach (array_chunk($recordIds, self::BATCH) as $ids) {
            [$added, $removed, $missing, $full] = $this->changeBatch($type, $ids, $add, $remove, $unknown);
            array_push($result['changed'], ...array_keys($added + $removed));
            array_push($result['missing'], ...$missing);
            array_push($result['full'], ...$full);
            if ($added !== [] || $removed !== []) {
                $this->eventManager->dispatch(
                    self::EVENT,
                    ['type' => $type->value, 'added' => $added, 'removed' => $removed]
                );
            }
        }
        return $result;
    }

    /**
     * Whether new tags are needed at all. Otherwise tags without any record would show up in the lists.
     *
     * @param int[] $recordIds
     * @param array<int, string> $add
     * @param array<int, string>|null $remove
     */
    private function canAnyTake(RecordType $type, array $recordIds, array $add, ?array $remove, int $unknown): bool
    {
        foreach (array_chunk($recordIds, self::BATCH) as $ids) {
            $existing = $this->getExisting($type, $ids, false);
            $current = $this->tag->getOfRecords($type, $existing);
            foreach ($existing as $recordId) {
                if ($this->hasRoom($current[$recordId] ?? [], $add, $remove, $unknown)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param array<int, string> $has
     * @param array<int, string> $add
     * @param array<int, string>|null $remove
     * @param int $unknown further tags to add that don't exist yet
     */
    private function hasRoom(array $has, array $add, ?array $remove, int $unknown): bool
    {
        $new = count(array_diff_key($add, $has)) + $unknown;

        return $new === 0 || count($has) + $new - count($this->getGone($has, $add, $remove)) <= self::MAX_TAGS;
    }

    /**
     * @param array<int, string> $has
     * @param array<int, string> $add
     * @param array<int, string>|null $remove
     * @return array<int, string>
     */
    private function getGone(array $has, array $add, ?array $remove): array
    {
        return array_diff_key($remove === null ? $has : array_intersect_key($has, $remove), $add);
    }

    /**
     * @param int[] $recordIds
     * @param array<int, string> $add
     * @param array<int, string>|null $remove
     * @param int $unknown more than 0 when no record can take the new tags
     * @return array{0: array<int, string[]>, 1: array<int, string[]>, 2: int[], 3: int[]}
     */
    private function changeBatch(RecordType $type, array $recordIds, array $add, ?array $remove, int $unknown): array
    {
        $connection = $this->resourceConnection->getConnection();
        $added = $removed = $full = $rows = [];
        $connection->beginTransaction();
        try {
            // Two changes of the same record wait for each other. Otherwise both could
            // add the same tag, and workflows would start twice.
            $existing = $this->getExisting($type, $recordIds, true);
            $current = $this->tag->getOfRecords($type, $existing);
            foreach ($existing as $recordId) {
                $has = $current[$recordId] ?? [];
                if ($unknown > 0 || !$this->hasRoom($has, $add, $remove, 0)) {
                    $full[] = $recordId;
                    continue;
                }
                foreach (array_diff_key($add, $has) as $tagId => $name) {
                    $rows[] = ['entity_id' => $recordId, 'tag_id' => $tagId];
                    $added[$recordId][] = $name;
                }
                $gone = $this->getGone($has, $add, $remove);
                if ($gone !== []) {
                    $removed[$recordId] = $gone;
                }
            }
            $this->store($type, $rows, $removed);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        return [
            $added,
            array_map('array_values', $removed),
            array_values(array_diff($recordIds, $existing)),
            $full,
        ];
    }

    /**
     * @param int[] $recordIds
     * @return int[]
     */
    private function getExisting(RecordType $type, array $recordIds, bool $isLocked): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_values(array_unique(array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName($type->getRecordTable()), ['entity_id'])
                ->where('entity_id IN (?)', $recordIds)
                ->order('entity_id')
                ->forUpdate($isLocked)
        ))));
    }

    /**
     * @param array<int, array{entity_id: int, tag_id: int}> $rows
     * @param array<int, array<int, string>> $removed
     */
    private function store(RecordType $type, array $rows, array $removed): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName($type->getLinkTable());
        if ($rows !== []) {
            $connection->insertOnDuplicate($table, $rows, ['tag_id']);
        }
        // Usually the same few tags for all records
        $recordsByTag = [];
        foreach ($removed as $recordId => $tags) {
            foreach (array_keys($tags) as $tagId) {
                $recordsByTag[$tagId][] = $recordId;
            }
        }
        foreach ($recordsByTag as $tagId => $ids) {
            $connection->delete($table, ['tag_id = ?' => $tagId, 'entity_id IN (?)' => $ids]);
        }
    }
}
