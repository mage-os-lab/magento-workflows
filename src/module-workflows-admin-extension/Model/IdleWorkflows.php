<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowHistory;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Workflows that never ran for a record although they work with its kind. Whoever misses one
 * sees here that it was off, or what it waits for.
 */
class IdleWorkflows
{
    private const LIMIT = 100;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly TriggerRegistry $triggerRegistry
    ) {
    }

    /**
     * @return array<int, array{name: string, trigger: string, isOn: bool, since: ?string}> by workflow ID, since in
     *     UTC, null when nobody knows
     */
    public function get(string $entityType, int $entityId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $workflows = $connection->fetchAssoc(
            $connection->select()
                ->from(
                    ['workflow' => $this->resourceConnection->getTableName('mageos_workflow')],
                    ['workflow_id', 'name', 'status', 'trigger_ref']
                )
                ->joinLeft(
                    ['execution' => $this->resourceConnection->getTableName('mageos_workflow_execution')],
                    'execution.workflow_id = workflow.workflow_id AND execution.entity_type = workflow.entity_type'
                    . $connection->quoteInto(' AND execution.entity_id = ?', $entityId, \Zend_Db::INT_TYPE)
                    . $connection->quoteInto(' AND execution.mode = ?', WorkflowExecutionInterface::MODE_LIVE),
                    []
                )
                ->where('execution.execution_id IS NULL')
                ->where('workflow.entity_type = ?', $entityType)
                ->where('workflow.trigger_type = ?', WorkflowInterface::TRIGGER_TYPE_EVENT)
                ->order('workflow.name')
                ->limit(self::LIMIT)
        );
        $switched = $this->getSwitchTimes(array_keys($workflows));

        return array_map(fn (array $workflow): array => [
            'name' => (string) $workflow['name'],
            'trigger' => (string) __(
                $this->triggerRegistry->getByEvent((string) $workflow['trigger_ref'])['label'] ?? ''
            ),
            'isOn' => (int) $workflow['status'] === WorkflowInterface::STATUS_ENABLED,
            'since' => $switched[$workflow['workflow_id']] ?? null,
        ], $workflows);
    }

    /**
     * @param int[] $workflowIds
     * @return array<int, string> when each one was last turned on or off
     */
    private function getSwitchTimes(array $workflowIds): array
    {
        if ($workflowIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();

        return $connection->fetchPairs(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('mageos_workflow_event'),
                    ['workflow_id', new Expression('MAX(created_at)')]
                )
                ->where('workflow_id IN (?)', $workflowIds, \Zend_Db::INT_TYPE)
                ->where('type IN (?)', [
                    WorkflowHistory::ENABLED,
                    WorkflowHistory::DISABLED,
                    WorkflowHistory::PAUSED,
                    WorkflowHistory::TRIAL,
                ])
                ->group('workflow_id')
        );
    }
}
