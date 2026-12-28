<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;

/**
 * In one chain, a workflow runs once for a record. A chain is an event and everything workflows do because of
 * it: five workflows that add a comment to an order whenever it gets a comment make five runs, not hundreds.
 *
 * Only a run whose conditions match counts. "Order status changed" can come twice in a chain, and the workflow
 * may be about the second status. An event can be about something of the record, like one tag: the workflow runs
 * once for each.
 */
class ChainGuard
{
    /** In the data of an event: what of the record it is about */
    public const KEY_PART = 'event_part';

    private const TABLE = 'mageos_workflow_debounce';
    private const PREFIX = 'chain:';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param string $root the first event, see WorkflowChain
     * @param array<string, mixed> $payload
     */
    public function hasRun(int $workflowId, int $entityId, string $root, array $payload): bool
    {
        return $entityId > 0 && $this->findRun($workflowId, $entityId, $this->getSlot($root, $payload)) !== null;
    }

    /**
     * Take the place for this run. Safe to repeat after a crash.
     *
     * @param array<string, mixed> $payload
     * @return bool false when another run of the workflow was faster
     */
    public function claim(WorkflowExecutionInterface $execution, string $root, array $payload): bool
    {
        $entityId = $execution->getEntityId();
        if ($entityId <= 0) {
            return true;
        }
        $executionId = (int) $execution->getExecutionId();
        $slot = $this->getSlot($root, $payload);
        /** @var Mysql $connection */
        $connection = $this->resourceConnection->getConnection();
        $connection->insertArray(
            $this->resourceConnection->getTableName(self::TABLE),
            ['workflow_id', 'entity_id', 'time_bucket', 'execution_id'],
            [[$execution->getWorkflowId(), $entityId, $slot, $executionId]],
            AdapterInterface::INSERT_IGNORE
        );
        $owner = $this->findRun($execution->getWorkflowId(), $entityId, $slot);

        // Without a row the workflow is gone, and nothing else can have taken its place
        return $owner === null || $owner === $executionId;
    }

    /**
     * @param array<string, mixed> $payload of a run for a related record, the event is in "origin"
     */
    private function getSlot(string $root, array $payload): string
    {
        $part = (string) ($payload['origin'][self::KEY_PART] ?? $payload[self::KEY_PART] ?? '');

        return self::PREFIX . ($part === '' ? $root : hash('md5', $root . ':' . $part));
    }

    private function findRun(int $workflowId, int $entityId, string $slot): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        $executionId = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::TABLE), ['execution_id'])
                ->where('workflow_id = ?', $workflowId)
                ->where('entity_id = ?', $entityId)
                ->where('time_bucket = ?', $slot)
        );
        return $executionId === false ? null : (int) $executionId;
    }
}
