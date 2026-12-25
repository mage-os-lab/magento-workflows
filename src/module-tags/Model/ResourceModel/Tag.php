<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use MageOS\Tags\Model\RecordType;

/**
 * Reads tags, and creates them
 */
class Tag
{
    public const TABLE = 'mageos_tag';

    /** Records per query */
    private const BATCH = 1000;

    /** So many choices a filter can offer */
    private const MAX_OPTIONS = 1000;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int[] $recordIds
     * @return array<int, array<int, string>> record ID => tag ID => name. Records without tags are left out.
     */
    public function getOfRecords(RecordType $type, array $recordIds): array
    {
        $connection = $this->getConnection();
        $tags = [];
        foreach (array_chunk($recordIds, self::BATCH) as $ids) {
            $select = $connection->select()
                ->from(['link' => $this->getTable($type->getLinkTable())], ['entity_id', 'tag_id'])
                ->join(['tag' => $this->getTable(self::TABLE)], 'tag.tag_id = link.tag_id', ['name'])
                ->where('link.entity_id IN (?)', $ids, \Zend_Db::INT_TYPE)
                ->order('tag.name');
            foreach ($connection->fetchAll($select) as $row) {
                $tags[(int) $row['entity_id']][(int) $row['tag_id']] = (string) $row['name'];
            }
        }
        return $tags;
    }

    /**
     * @param int[] $tagIds
     * @return array<int, string> tag ID => name
     */
    public function getNames(array $tagIds): array
    {
        $connection = $this->getConnection();

        return $tagIds === [] ? [] : array_map('strval', $connection->fetchPairs(
            $connection->select()
                ->from($this->getTable(self::TABLE), ['tag_id', 'name'])
                ->where('tag_id IN (?)', $tagIds, \Zend_Db::INT_TYPE)
        ));
    }

    /**
     * @param array<int|string, string> $names key => name from TagNames
     * @return array<int, string> tag ID => name as stored. Unknown tags are left out.
     */
    public function find(array $names): array
    {
        if ($names === []) {
            return [];
        }
        $connection = $this->getConnection();

        return array_map('strval', $connection->fetchPairs(
            $connection->select()
                ->from($this->getTable(self::TABLE), ['tag_id', 'name'])
                ->where('name_key IN (?)', $this->getKeys($names))
        ));
    }

    /**
     * @param array<int|string, string> $names key => name from TagNames
     * @return array<int, string> tag ID => name as stored
     */
    public function findOrCreate(array $names): array
    {
        $found = $this->find($names);
        if (count($found) === count($names)) {
            return $found;
        }
        $rows = [];
        foreach ($names as $key => $name) {
            $rows[] = ['name' => $name, 'name_key' => (string) $key];
        }
        // Somebody else may create the same tag right now: the first spelling wins
        $this->getConnection()->insertOnDuplicate($this->getTable(self::TABLE), $rows, ['name_key']);

        return $this->find($names);
    }

    /**
     * Records that have one of these tags. As SQL, because there can be many.
     *
     * @param int[] $tagIds
     */
    public function getRecordsSelect(RecordType $type, array $tagIds): Select
    {
        return $this->getConnection()->select()
            ->from($this->getTable($type->getLinkTable()), ['entity_id'])
            ->where('tag_id IN (?)', $tagIds ?: [0], \Zend_Db::INT_TYPE);
    }

    /**
     * Tags to choose from while somebody types. Those that this kind of record uses come first.
     *
     * @return string[]
     */
    public function suggest(RecordType $type, string $text, int $limit = 10): array
    {
        $connection = $this->getConnection();
        $text = addcslashes(trim($text), '\\%_');
        $isUsed = $connection->select()
            ->from(['link' => $this->getTable($type->getLinkTable())], [new \Zend_Db_Expr('1')])
            ->where('link.tag_id = tag.tag_id')
            ->limit(1);
        $select = $connection->select()
            ->from(['tag' => $this->getTable(self::TABLE)], ['name'])
            ->order(new \Zend_Db_Expr('EXISTS (' . $isUsed . ') DESC'))
            ->order(new \Zend_Db_Expr($connection->quoteInto('tag.name LIKE ? DESC', $text . '%')))
            ->order('tag.name')
            ->limit($limit);
        if ($text !== '') {
            $select->where('tag.name LIKE ?', '%' . $text . '%');
        }
        return array_map('strval', $connection->fetchCol($select));
    }

    /**
     * The tags that this kind of record uses
     *
     * @return array<int, string> tag ID => name
     */
    public function getUsed(RecordType $type): array
    {
        $connection = $this->getConnection();
        $isUsed = $connection->select()
            ->from(['link' => $this->getTable($type->getLinkTable())], [new \Zend_Db_Expr('1')])
            ->where('link.tag_id = tag.tag_id')
            ->limit(1);

        return array_map('strval', $connection->fetchPairs(
            $connection->select()
                ->from(['tag' => $this->getTable(self::TABLE)], ['tag_id', 'name'])
                ->where('EXISTS (' . $isUsed . ')')
                ->order('tag.name')
                ->limit(self::MAX_OPTIONS)
        ));
    }

    /**
     * @param array<int|string, string> $names
     * @return string[] a tag like "2026" is a number as an array key, and numbers match more than texts in SQL
     */
    private function getKeys(array $names): array
    {
        return array_map('strval', array_keys($names));
    }

    private function getConnection(): AdapterInterface
    {
        return $this->resourceConnection->getConnection();
    }

    private function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
