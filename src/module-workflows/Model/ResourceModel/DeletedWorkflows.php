<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;

/**
 * Names of deleted workflows, for the runs they leave behind: an order that was put on hold
 * still says by which workflow.
 */
class DeletedWorkflows
{
    public const TABLE = 'mageos_workflow_deleted';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function add(int $workflowId, string $name, string $author): void
    {
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'workflow_id' => $workflowId,
                'name' => $name,
                'deleted_by' => $author,
                'deleted_at' => gmdate('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * Only those that still have runs
     *
     * @param int[]|null $workflowIds null for all
     * @return array<int, string> workflow ID => "Large orders (deleted)"
     */
    public function getLabels(?array $workflowIds = null): array
    {
        if ($workflowIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName(self::TABLE), ['workflow_id', 'name'])
            ->order('name');
        if ($workflowIds !== null) {
            $select->where('workflow_id IN (?)', $workflowIds, \Zend_Db::INT_TYPE);
        }
        return array_map(
            static fn ($name): string => (string) __('%1 (deleted)', $name),
            $connection->fetchPairs($select)
        );
    }

    /**
     * Forget those whose last run is gone
     */
    public function prune(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $runs = $connection->select()
            ->from(
                ['run' => $this->resourceConnection->getTableName('mageos_workflow_execution')],
                [new Expression('1')]
            )
            ->where('run.workflow_id = deleted.workflow_id');
        $workflowIds = $connection->fetchCol(
            $connection->select()
                ->from(['deleted' => $this->resourceConnection->getTableName(self::TABLE)], 'workflow_id')
                ->where('NOT EXISTS (' . $runs . ')')
        );
        if ($workflowIds !== []) {
            $connection->delete(
                $this->resourceConnection->getTableName(self::TABLE),
                ['workflow_id IN (?)' => $workflowIds]
            );
        }
    }
}
