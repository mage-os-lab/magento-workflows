<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Tags\Api\TagManagementInterface;
use MageOS\Tags\Model\ResourceModel\Tag;

class TagManagement implements TagManagementInterface
{
    public function __construct(
        private readonly TagNames $tagNames,
        private readonly TagWriter $tagWriter,
        private readonly Tag $tag,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getList(string $type, int $recordId): array
    {
        $recordType = RecordType::fromName($type);
        $tags = $this->read($recordType, $recordId);
        if ($tags === [] && !$this->exists($recordType, $recordId)) {
            throw new NoSuchEntityException($recordType->describeMissing($recordId));
        }
        return $tags;
    }

    /**
     * @inheritDoc
     */
    public function add(string $type, int $recordId, array $tags): array
    {
        return $this->change($type, $recordId, $this->tagNames->clean($tags), []);
    }

    /**
     * @inheritDoc
     */
    public function remove(string $type, int $recordId, array $tags): array
    {
        return $this->change($type, $recordId, [], $this->tagNames->clean($tags));
    }

    /**
     * @inheritDoc
     */
    public function replace(string $type, int $recordId, array $tags): array
    {
        return $this->change($type, $recordId, $this->tagNames->clean($tags), null);
    }

    /**
     * @param array<string, string> $add
     * @param array<string, string>|null $remove
     * @return string[]
     * @throws LocalizedException
     */
    private function change(string $type, int $recordId, array $add, ?array $remove): array
    {
        $recordType = RecordType::fromName($type);
        if (!$this->exists($recordType, $recordId)) {
            throw new NoSuchEntityException($recordType->describeMissing($recordId));
        }
        if ($this->tagWriter->change($recordType, [$recordId], $add, $remove)['full'] !== []) {
            throw new LocalizedException(
                __('That\'s too many tags. Up to %1 are possible. Remove some first.', TagWriter::MAX_TAGS)
            );
        }
        return $this->read($recordType, $recordId);
    }

    /**
     * @return string[]
     */
    private function read(RecordType $type, int $recordId): array
    {
        return array_values($this->tag->getOfRecords($type, [$recordId])[$recordId] ?? []);
    }

    private function exists(RecordType $type, int $recordId): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName($type->getRecordTable()), ['entity_id'])
                ->where('entity_id = ?', $recordId)
        );
    }
}
