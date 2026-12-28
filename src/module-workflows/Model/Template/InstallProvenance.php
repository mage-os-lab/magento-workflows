<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;

/**
 * Which template a workflow came from, with the values of its form. A secret is only there by its
 * name.
 */
class InstallProvenance
{
    private const TABLE = 'mageos_workflow_template_install';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param array<string, mixed> $parameters resolved parameter snapshot (no secret values)
     * @return int the new install_id
     */
    public function record(
        int $workflowId,
        string $templateCode,
        string $templateVersion,
        array $parameters,
        string $installedBy
    ): int {
        /** @var Mysql $connection */
        $connection = $this->resourceConnection->getConnection();
        $connection->insert($this->getTable(), [
            'workflow_id' => $workflowId,
            'template_code' => $templateCode,
            'template_version' => $templateVersion,
            'parameters' => (string) json_encode($parameters, JSON_UNESCAPED_SLASHES),
            'installed_by' => $installedBy,
        ]);

        return (int) $connection->lastInsertId($this->getTable());
    }

    /**
     * @return array<string, mixed>|null null when the workflow doesn't come from a template
     */
    public function getByWorkflowId(int $workflowId): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->getTable())
            ->where('workflow_id = ?', $workflowId)
            ->order('install_id DESC')
            ->limit(1);

        $row = $connection->fetchRow($select);
        return is_array($row) && $row !== [] ? $row : null;
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}
