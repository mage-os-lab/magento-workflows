<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;

/**
 * Changes to a workflow that are not live yet: at most one draft per workflow.
 */
class WorkflowDraft
{
    public const TABLE = 'mageos_workflow_draft';

    private const HISTORY_TABLE = 'mageos_workflow_draft_history';
    /** Earlier drafts per workflow. Each has a whole workflow in it. */
    private const MAX_KEPT = 10;

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array{settings: array<string, mixed>, base_version: int, updated_at: string, updated_by: ?string,
     *     session: ?string}|null
     */
    public function get(int $workflowId): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $row = $connection->fetchRow(
            $connection->select()->from($this->getTable())->where('workflow_id = ?', $workflowId)
        );
        if (!$row) {
            return null;
        }
        return [
            'settings' => (array) json_decode((string) $row['settings'], true),
            'base_version' => (int) $row['base_version'],
            'updated_at' => (string) $row['updated_at'],
            'updated_by' => $row['updated_by'],
            'session' => $row['session'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @param string|null $session names the open editor, see WorkflowLifecycle::saveDraft()
     */
    public function save(
        int $workflowId,
        array $settings,
        int $baseVersion,
        string $updatedAt,
        string $author,
        ?string $session = null
    ): void {
        $this->resourceConnection->getConnection()->insertOnDuplicate($this->getTable(), [
            'workflow_id' => $workflowId,
            'settings' => self::encode($settings),
            'base_version' => $baseVersion,
            'updated_at' => $updatedAt,
            'updated_by' => $author,
            'session' => $session,
        ]);
    }

    /**
     * Put a draft aside, so that it can be brought back
     *
     * @param array{settings: array<string, mixed>, updated_at: string, updated_by: ?string} $draft
     */
    public function keep(int $workflowId, array $draft): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::HISTORY_TABLE);
        $connection->insert($table, [
            'workflow_id' => $workflowId,
            'settings' => self::encode($draft['settings']),
            'updated_at' => $draft['updated_at'],
            'updated_by' => $draft['updated_by'],
        ]);
        $kept = $connection->fetchCol(
            $connection->select()->from($table, 'draft_id')
                ->where('workflow_id = ?', $workflowId)
                ->order('draft_id DESC')
                ->limit(self::MAX_KEPT)
        );
        $connection->delete($table, ['workflow_id = ?' => $workflowId, 'draft_id < ?' => (int) min($kept)]);
    }

    /**
     * Earlier drafts, newest first
     *
     * @return array<int, array{draft_id: int, settings: array<string, mixed>, updated_at: string, updated_by: ?string}>
     */
    public function getKept(int $workflowId, ?int $draftId = null): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName(self::HISTORY_TABLE))
            ->where('workflow_id = ?', $workflowId)
            ->order('draft_id DESC');
        if ($draftId !== null) {
            $select->where('draft_id = ?', $draftId);
        }
        return array_map(static fn (array $row): array => [
            'draft_id' => (int) $row['draft_id'],
            'settings' => (array) json_decode((string) $row['settings'], true),
            'updated_at' => (string) $row['updated_at'],
            'updated_by' => $row['updated_by'],
        ], $connection->fetchAll($select));
    }

    public function delete(int $workflowId): void
    {
        $this->resourceConnection->getConnection()->delete($this->getTable(), ['workflow_id = ?' => $workflowId]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function encode(array $settings): string
    {
        return json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
