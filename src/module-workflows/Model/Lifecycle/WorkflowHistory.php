<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\Data\WorkflowInterface;

/**
 * Who turned a workflow on or off and when, and other things that happened to it apart
 * from new versions.
 */
class WorkflowHistory
{
    public const ENABLED = 'enabled';
    public const DISABLED = 'disabled';
    public const PAUSED = 'paused';
    public const TRIAL = 'trial';
    public const IMPORTED = 'imported';
    public const RESTORED = 'restored';

    private const TYPE_OF_STATUS = [
        WorkflowInterface::STATUS_ENABLED => self::ENABLED,
        WorkflowInterface::STATUS_DISABLED => self::DISABLED,
        WorkflowInterface::STATUS_SUSPENDED => self::PAUSED,
        WorkflowInterface::STATUS_SHADOW => self::TRIAL,
    ];

    private const TABLE = 'mageos_workflow_event';
    private const MAX_EVENTS = 100;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Author $author
    ) {
    }

    public function add(int $workflowId, string $type): void
    {
        $this->resourceConnection->getConnection()->insert(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'workflow_id' => $workflowId,
                'type' => $type,
                'author' => $this->author->getName(),
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * @param int|null $before null for a new workflow
     */
    public function addStatus(int $workflowId, ?int $before, int $after): void
    {
        $type = self::TYPE_OF_STATUS[$after] ?? null;
        // A new workflow is off, that's nothing to report
        if ($type !== null && $after !== ($before ?? WorkflowInterface::STATUS_DISABLED)) {
            $this->add($workflowId, $type);
        }
    }

    /**
     * Newest first
     *
     * @return array<int, array{type: string, at: string, author: ?string}>
     */
    public function get(int $workflowId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::TABLE), ['type', 'author', 'created_at'])
                ->where('workflow_id = ?', $workflowId)
                ->order('event_id DESC')
                ->limit(self::MAX_EVENTS)
        );
        return array_map(static fn (array $row): array => [
            'type' => (string) $row['type'],
            'at' => WorkflowLifecycle::isoDate((string) $row['created_at']),
            'author' => Author::getLabel($row['author']),
        ], $rows);
    }
}
