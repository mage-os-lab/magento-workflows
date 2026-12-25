<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;

/**
 * Tags to group workflows in the list. They don't belong to a version.
 */
class WorkflowTags
{
    public const TABLE = 'mageos_workflow_tag';

    private const MAX_LENGTH = 64;
    private const MAX_TAGS = 20;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int[] $workflowIds
     * @return array<int, string[]> by workflow ID
     */
    public function get(array $workflowIds): array
    {
        if ($workflowIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->getTable(), ['workflow_id', 'tag'])
                ->where('workflow_id IN (?)', $workflowIds, \Zend_Db::INT_TYPE)
                ->order('tag')
        );
        $tags = [];
        foreach ($rows as $row) {
            $tags[(int) $row['workflow_id']][] = (string) $row['tag'];
        }
        return $tags;
    }

    /**
     * @return string[] every tag in use
     */
    public function getAll(): array
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->fetchCol(
            $connection->select()->distinct()->from($this->getTable(), 'tag')->order('tag')
        );
    }

    /**
     * Replace the tags of a workflow.
     *
     * @param string[] $tags
     * @return string[] as stored
     */
    public function save(int $workflowId, array $tags): array
    {
        $tags = self::normalize($tags);
        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            $connection->delete($this->getTable(), ['workflow_id = ?' => $workflowId]);
            if ($tags !== []) {
                $connection->insertOnDuplicate($this->getTable(), array_map(
                    static fn (string $tag): array => ['workflow_id' => $workflowId, 'tag' => $tag],
                    $tags
                ));
            }
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        return $tags;
    }

    /**
     * Trim, and drop empty tags and those that differ only in upper and lower case.
     *
     * @param string[] $tags
     * @return string[]
     */
    public static function normalize(array $tags): array
    {
        $unique = [];
        foreach ($tags as $tag) {
            $tag = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $tag)), 0, self::MAX_LENGTH);
            if ($tag !== '') {
                $unique[mb_strtolower($tag)] ??= $tag;
            }
        }
        return array_slice(array_values($unique), 0, self::MAX_TAGS);
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
