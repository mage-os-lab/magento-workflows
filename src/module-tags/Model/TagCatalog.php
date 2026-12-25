<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\DuplicateException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Tags\Model\ResourceModel\Tag;

/**
 * Housekeeping for the tags of the whole shop. No record gets or loses a tag
 * in the eyes of a workflow, so none of this dispatches "mageos_tags_changed".
 */
class TagCatalog
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly TagNames $tagNames,
        private readonly Tag $tag
    ) {
    }

    /**
     * @return string the name as stored
     * @throws LocalizedException
     */
    public function rename(int $tagId, string $name): string
    {
        [$key, $name] = $this->cleanName($name);
        $other = array_diff_key($this->tag->find([$key => $name]), [$tagId => true]);
        $connection = $this->resourceConnection->getConnection();
        try {
            if ($other !== []) {
                throw new DuplicateException();
            }
            $connection->update(
                $this->getTable(Tag::TABLE),
                ['name' => $name, 'name_key' => $key],
                ['tag_id = ?' => $tagId]
            );
        } catch (DuplicateException $e) {
            throw new LocalizedException(
                __('There is already a tag "%1". To combine the two, select both and choose "Merge".', $name),
                $e
            );
        }
        if ($this->tag->find([$key => $name]) === []) {
            throw new NoSuchEntityException(__('This tag no longer exists.'));
        }
        return $name;
    }

    /**
     * Everything that has one of the tags gets the one with this name instead
     *
     * @param int[] $tagIds
     * @return string the name as stored
     * @throws LocalizedException
     */
    public function merge(array $tagIds, string $name): string
    {
        [$key, $name] = $this->cleanName($name);
        $target = $this->tag->findOrCreate([$key => $name]);
        $targetId = (int) array_key_first($target);
        $tagIds = array_values(array_diff(array_map('intval', $tagIds), [$targetId]));
        if ($tagIds === []) {
            return $target[$targetId];
        }

        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            foreach (RecordType::cases() as $type) {
                $select = $connection->select()
                    ->distinct()
                    ->from(
                        $this->getTable($type->getLinkTable()),
                        ['entity_id', 'tag_id' => new \Zend_Db_Expr((string) $targetId)]
                    )
                    ->where('tag_id IN (?)', $tagIds, \Zend_Db::INT_TYPE);
                $connection->query($connection->insertFromSelect(
                    $select,
                    $this->getTable($type->getLinkTable()),
                    ['entity_id', 'tag_id'],
                    AdapterInterface::INSERT_IGNORE
                ));
            }
            $this->delete($tagIds);
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        return $target[$targetId];
    }

    /**
     * Removes the tags from every record too
     *
     * @param int[] $tagIds
     * @return int how many there were
     */
    public function delete(array $tagIds): int
    {
        return $tagIds === [] ? 0 : (int) $this->resourceConnection->getConnection()->delete(
            $this->getTable(Tag::TABLE),
            ['tag_id IN (?)' => array_map('intval', $tagIds)]
        );
    }

    /**
     * @return array{0: string, 1: string} key and name
     * @throws LocalizedException
     */
    private function cleanName(string $name): array
    {
        $clean = $this->tagNames->clean([$name]);
        if ($clean === []) {
            throw new LocalizedException(__('Enter a name for the tag.'));
        }
        return [(string) array_key_first($clean), reset($clean)];
    }

    private function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}
