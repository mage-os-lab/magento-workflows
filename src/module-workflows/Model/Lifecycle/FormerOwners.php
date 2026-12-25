<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\Data\WorkflowInterface;

/**
 * Workflows that are on, although the person who turned them on has left or may
 * no longer do that.
 *
 * A workflow belongs to the shop, so it keeps running. Someone should just know
 * that nobody may feel responsible for it any more.
 */
class FormerOwners
{
    /** Rows of the first one stand for a role that may do everything */
    private const RESOURCES = ['Magento_Backend::all', 'MageOS_Workflows::enable'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Author $author
    ) {
    }

    /**
     * Reads the permission from the table: the ACL object of Magento only knows the
     * role of the person who is logged in.
     *
     * @return array<int, array{id: int, name: string, owner: string, hasLeft: bool}>
     */
    public function getWorkflows(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->distinct()
                ->from(
                    ['workflow' => $this->resourceConnection->getTableName('mageos_workflow')],
                    ['workflow_id', 'name', 'enabled_by']
                )
                ->joinLeft(
                    ['user' => $this->resourceConnection->getTableName('admin_user')],
                    'user.user_id = workflow.enabled_by_id AND user.is_active = 1',
                    ['user_id']
                )
                ->joinLeft(
                    ['role' => $this->resourceConnection->getTableName('authorization_role')],
                    'role.user_id = user.user_id AND role.role_type = \'U\' AND role.user_type = '
                    . $connection->quote((string) UserContextInterface::USER_TYPE_ADMIN),
                    []
                )
                ->joinLeft(
                    ['rule' => $this->resourceConnection->getTableName('authorization_rule')],
                    'rule.role_id = role.parent_id AND rule.permission = \'allow\' AND '
                    . $connection->quoteInto('rule.resource_id IN (?)', self::RESOURCES),
                    []
                )
                ->where('workflow.status = ?', WorkflowInterface::STATUS_ENABLED)
                ->where('workflow.enabled_by_id IS NOT NULL')
                ->where('rule.rule_id IS NULL')
                ->order('workflow.name')
        );
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['workflow_id'],
            'name' => (string) $row['name'],
            'owner' => (string) $row['enabled_by'],
            'hasLeft' => $row['user_id'] === null,
        ], $rows);
    }

    /**
     * The person who is logged in keeps an eye on these workflows from now on
     */
    public function takeOver(): int
    {
        $ids = array_column($this->getWorkflows(), 'id');
        $connection = $this->resourceConnection->getConnection();
        return $ids === [] ? 0 : $connection->update(
            $this->resourceConnection->getTableName('mageos_workflow'),
            $this->author->getOwnerData(),
            ['workflow_id IN (?)' => $ids]
        );
    }
}
