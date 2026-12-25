<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Definition\Definition;

/**
 * The definitions a page of runs used. They are big, and most runs share one, so each
 * version of a workflow is read once.
 */
class RunDefinitions
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param int[] $executionIds
     * @return array<int, Definition> by execution ID, without runs whose definition can't be read
     */
    public function get(array $executionIds): array
    {
        if ($executionIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mageos_workflow_execution');
        $runs = $connection->fetchAll(
            $connection->select()
                ->from($table, ['execution_id', 'workflow_id', 'workflow_version'])
                ->where('execution_id IN (?)', $executionIds, \Zend_Db::INT_TYPE)
        );
        $sources = [];
        foreach ($runs as $run) {
            $sources[$run['workflow_id'] . '/' . $run['workflow_version']][] = (int) $run['execution_id'];
        }
        if ($sources === []) {
            return [];
        }
        $snapshots = $connection->fetchPairs(
            $connection->select()
                ->from($table, ['execution_id', 'definition_snapshot'])
                ->where('execution_id IN (?)', array_column($sources, 0), \Zend_Db::INT_TYPE)
        );
        $definitions = [];
        foreach ($sources as $sameVersion) {
            try {
                $definition = Definition::fromJson((string) ($snapshots[$sameVersion[0]] ?? ''));
            } catch (\InvalidArgumentException) {
                continue; // these runs failed because of it
            }
            $definitions += array_fill_keys($sameVersion, $definition);
        }
        return $definitions;
    }
}
