<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\ResourceModel;

use Magento\Framework\Model\ResourceModel\Db\AbstractDb;

/**
 * Insert-only archive of prior workflow definitions; powers the change-history UI.
 * No model class — rows are written on version bump and read via plain selects.
 */
class WorkflowRevision extends AbstractDb
{
    protected function _construct(): void
    {
        $this->_init('mageos_workflow_revision', 'revision_id');
    }

    /**
     * Archive a prior definition revision
     *
     * @param array<string, mixed>|null $settings all fields, see WorkflowFields
     */
    public function archive(
        int $workflowId,
        int $version,
        string $definition,
        ?string $conditionsSerialized,
        ?array $settings = null,
        ?string $appliedAt = null,
        ?string $appliedBy = null
    ): void {
        $this->getConnection()->insertOnDuplicate(
            $this->getMainTable(),
            [
                'workflow_id' => $workflowId,
                'version' => $version,
                'definition' => $definition,
                'conditions_serialized' => $conditionsSerialized,
                'settings' => $settings !== null
                    ? json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)
                    : null,
                'applied_at' => $appliedAt,
                'applied_by' => $appliedBy,
            ],
            ['definition', 'conditions_serialized', 'settings', 'applied_at', 'applied_by']
        );
    }

    /**
     * Archived revisions for one workflow, newest first
     *
     * @return array<int, array<string, mixed>>
     */
    public function getRevisions(int $workflowId, ?int $version = null, ?int $limit = null): array
    {
        $connection = $this->getConnection();
        $select = $connection->select()
            ->from($this->getMainTable())
            ->where('workflow_id = ?', $workflowId)
            ->order('version DESC');
        if ($version !== null) {
            $select->where('version = ?', $version);
        }
        if ($limit !== null) {
            $select->limit($limit);
        }

        return $connection->fetchAll($select);
    }
}
