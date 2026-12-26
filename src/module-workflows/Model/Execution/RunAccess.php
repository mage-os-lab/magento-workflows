<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Model\Action\ActionPermissions;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Relation\RelationPool;

/**
 * Whether the current user may see what a run worked with: its own record, the ones its
 * "Get data" steps looked up, and the related ones its conditions looked at. Their fields end
 * up in every step.
 */
class RunAccess
{
    private const GET_DATA = 'data.';

    /**
     * @param array<string, array<string, string>> $triggerPermissions Trigger setting => required record permissions.
     */
    public function __construct(
        private readonly RecordAccess $recordAccess,
        private readonly ActionPool $actionPool,
        private readonly ResourceConnection $resourceConnection,
        private readonly RelationPool $relationPool,
        private readonly array $triggerPermissions = []
    ) {
    }

    public function isAllowed(WorkflowExecutionInterface $execution): bool
    {
        $context = json_decode((string) $execution->getContext(), true);

        return $this->mayRead(
            (string) ($context['workflow']['entity_type'] ?? ''),
            $execution->getDefinitionSnapshot(),
            $execution instanceof DataObject ? (string) $execution->getData('condition_checks') : ''
        );
    }

    /**
     * The same for a list of runs
     *
     * @param int[] $executionIds
     * @return int[] the runs whose data the user may not see
     */
    public function findHidden(array $executionIds): array
    {
        if ($executionIds === [] || $this->isEverythingAllowed()) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $runs = $connection->fetchAll(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('mageos_workflow_execution'),
                    ['execution_id', 'entity_type', 'definition_snapshot', 'condition_checks']
                )
                ->where('execution_id IN (?)', $executionIds)
        );
        $hidden = array_filter($runs, fn (array $run): bool => !$this->mayRead(
            (string) $run['entity_type'],
            (string) $run['definition_snapshot'],
            (string) $run['condition_checks']
        ));
        return array_map('intval', array_column($hidden, 'execution_id'));
    }

    /**
     * @param string $conditionChecks what the conditions of the workflow found, see ConditionReport
     */
    private function mayRead(string $entityType, string $definition, string $conditionChecks): bool
    {
        $relatedTypes = [
            ...array_column((array) json_decode($conditionChecks, true), 'record'),
            ...$this->getRelatedTypes($definition),
        ];
        foreach (array_unique([$entityType, ...$relatedTypes]) as $type) {
            if (!$this->recordAccess->isAllowed($type)) {
                return false;
            }
        }
        $snapshot = json_decode($definition, true);
        foreach (array_keys((array) ($snapshot['trigger_config'] ?? [])) as $setting) {
            if (!$this->mayReadStart((string) $setting)) {
                return false;
            }
        }
        foreach ((array) ($snapshot['steps'] ?? []) as $step) {
            $code = (string) ($step['action'] ?? '');
            if ($this->actionPool->has($code) && !$this->mayReadResult($code, $this->actionPool->get($code))) {
                return false;
            }
        }
        return true;
    }

    /**
     * The conditions of steps are JSON within the JSON of the definition
     *
     * @return string[] the kinds of related records they look at
     */
    private function getRelatedTypes(string $definition): array
    {
        preg_match_all('/"relation\\\\*"\s*:\s*\\\\*"([^"\\\\]+)/', $definition, $found);

        return array_map(
            fn (string $code): string => $this->relationPool->get($code)->getTargetEntityType(),
            array_filter(array_unique($found[1]), [$this->relationPool, 'has'])
        );
    }

    /**
     * The permission of a "Get data" step is the one that shows its records in the admin. That of any other step is
     * about adding it to a workflow.
     */
    private function mayReadResult(string $code, ActionInterface $action): bool
    {
        if (!$action instanceof ActionMetadataInterface
            || (!$action instanceof ReturnsRecordsInterface && !str_starts_with($code, self::GET_DATA))
        ) {
            return true;
        }
        return ActionPermissions::allows($action, $action->getAclResource(), $this->recordAccess->hasPermission(...));
    }

    private function mayReadStart(string $setting): bool
    {
        foreach ($this->triggerPermissions[$setting] ?? [] as $permission) {
            if (!$this->recordAccess->hasPermission($permission)) {
                return false;
            }
        }
        return true;
    }

    private function isEverythingAllowed(): bool
    {
        if (!$this->recordAccess->isEverythingAllowed()) {
            return false;
        }
        foreach (array_keys($this->triggerPermissions) as $setting) {
            if (!$this->mayReadStart($setting)) {
                return false;
            }
        }
        foreach ($this->actionPool->getAll() as $code => $action) {
            if (!$this->mayReadResult((string) $code, $action)) {
                return false;
            }
        }
        return true;
    }
}
