<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;

/**
 * Numbers for the workflow list, in one query for all workflows of a page.
 */
class RunStatistics
{
    private const TABLE = 'mageos_workflow_execution';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * Runs that stopped at the conditions of the workflow count as "skipped" only. "retrying" are the runs that
     * wait right now for the next attempt after an error, so they are problems, too.
     *
     * @param int[] $workflowIds
     * @return array<int, array{last_run: ?string, runs: int, errors: int, skipped: int, retrying: int}> by workflow
     *     ID, dates in UTC
     */
    public function get(array $workflowIds, int $days = 7): array
    {
        if ($workflowIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);
        // MAX() per workflow and status comes from the index alone, the counts read only the last days
        $latest = $connection->select()
            ->from($table, ['workflow_id', 'status', 'last_run' => new Expression('MAX(triggered_at)')])
            ->where('workflow_id IN (?)', $workflowIds, \Zend_Db::INT_TYPE)
            ->where('mode = ?', WorkflowExecutionInterface::MODE_LIVE)
            ->group(['workflow_id', 'status']);
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['latest' => $latest], ['workflow_id', 'status', 'last_run'])
                ->joinLeft(
                    ['recent' => $table],
                    'recent.workflow_id = latest.workflow_id AND recent.status = latest.status AND '
                    . $connection->quoteInto('recent.mode = ?', WorkflowExecutionInterface::MODE_LIVE) . ' AND '
                    . $connection->quoteInto('recent.triggered_at >= ?', gmdate('Y-m-d H:i:s', time() - $days * 86400)),
                    ['runs' => new Expression('COUNT(recent.execution_id)')]
                )
                ->group(['latest.workflow_id', 'latest.status', 'latest.last_run'])
        );

        $retrying = $connection->fetchPairs(
            $connection->select()
                ->from($table, ['workflow_id', new Expression('COUNT(*)')])
                // Only waiting runs have it, and without the status the index alone answers
                ->where('waiting_for = ?', WorkflowExecutionInterface::WAITING_FOR_RETRY)
                ->where('workflow_id IN (?)', $workflowIds, \Zend_Db::INT_TYPE)
                ->group('workflow_id')
        );

        $statistics = [];
        foreach ($rows as $row) {
            $current = $statistics[(int) $row['workflow_id']] ?? [
                'last_run' => null,
                'runs' => 0,
                'errors' => 0,
                'skipped' => 0,
                'retrying' => (int) ($retrying[$row['workflow_id']] ?? 0),
            ];
            if ($row['status'] === WorkflowExecutionInterface::STATUS_SKIPPED) {
                $current['skipped'] = (int) $row['runs'];
            } else {
                $current['last_run'] = max($current['last_run'], $row['last_run']);
                $current['runs'] += (int) $row['runs'];
            }
            if ($row['status'] === WorkflowExecutionInterface::STATUS_FAILED) {
                $current['errors'] = (int) $row['runs'];
            }
            $statistics[(int) $row['workflow_id']] = $current;
        }
        return $statistics;
    }
}
