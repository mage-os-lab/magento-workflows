<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Execution;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\WorkflowsAdminUi\Model\OptionLabel;
use MageOS\WorkflowsAdminUi\Model\Source\EntityType;

/**
 * Names the order, customer or product a run is about, and where to open it.
 */
class RecordLinks
{
    public function __construct(
        private readonly EntityLookupPool $lookupPool,
        private readonly EntityType $entityTypes,
        private readonly RecordUrls $recordUrls,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param array<int, array{execution_id: int|string, entity_type: ?string, entity_id: int|string}> $runs
     * @return array<int, array{label: string, url: string}> by execution ID
     */
    public function get(array $runs): array
    {
        $idsByType = [];
        $withoutRecord = [];
        foreach ($runs as $run) {
            if ((int) $run['entity_id'] > 0) {
                $idsByType[(string) $run['entity_type']][] = (int) $run['entity_id'];
            } else {
                $withoutRecord[] = (int) $run['execution_id'];
            }
        }
        $labels = [];
        foreach ($idsByType as $entityType => $ids) {
            $labels[$entityType] = $this->lookupPool->getLabels((string) $entityType, $ids);
        }
        $counts = $this->countCollected($withoutRecord);

        $links = [];
        foreach ($runs as $run) {
            $type = (string) $run['entity_type'];
            // The ID belongs to something else then, like the run that failed
            $id = $type === WorkflowInterface::ENTITY_TYPE_NONE ? 0 : (int) $run['entity_id'];
            $typeLabel = $type === '' ? '' : OptionLabel::resolve($this->entityTypes, $type);
            if ($id > 0) {
                $label = $labels[$type][$id] ?? null;
                $mayOpen = $this->lookupPool->has($type);
                $deleted = $label === null && $mayOpen;
                // The link would only lead to "access denied"
                $isClosed = !$mayOpen && in_array($type, $this->lookupPool->getEntityTypes(), true);
                $links[(int) $run['execution_id']] = [
                    'label' => $deleted
                        ? (string) __('%1 %2 (deleted)', $typeLabel, $id)
                        : trim($typeLabel . ' ' . ($label ?? $id)),
                    'url' => $deleted || $isClosed ? '' : $this->recordUrls->get($type, $id),
                ];
            } else {
                $count = $counts[(int) $run['execution_id']] ?? null;
                $links[(int) $run['execution_id']] = [
                    'label' => $count === null ? '' : (string) __('%1, %2 collected', $typeLabel, $count),
                    'url' => '',
                ];
            }
        }
        return $links;
    }

    /**
     * Runs over several collected records have no record of their own.
     *
     * @param int[] $executionIds
     * @return array<int, int>
     */
    private function countCollected(array $executionIds): array
    {
        if ($executionIds === []) {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();
        $contexts = $connection->fetchPairs(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('mageos_workflow_execution'),
                    ['execution_id', 'context']
                )
                ->where('execution_id IN (?)', $executionIds)
        );
        $counts = [];
        foreach ($contexts as $executionId => $context) {
            $trigger = json_decode((string) $context, true)['trigger'] ?? [];
            if (($trigger['batch'] ?? null) === true) {
                $counts[(int) $executionId] = (int) ($trigger['count'] ?? 0);
            }
        }
        return $counts;
    }
}
