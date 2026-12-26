<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * The roles and people who have the permission to decide. A step that names anybody else
 * would wait until its time is up.
 */
class PossibleDeciders
{
    private const PERMISSIONS = ['MageOS_WorkflowsApprovals::approvals_decide', 'Magento_Backend::all'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, string> name => name
     */
    public function getRoles(): array
    {
        $names = $this->loadRoles();
        natcasesort($names);

        return array_combine($names, $names);
    }

    /**
     * @return array<string, string> username => "Anna Test (anna)"
     */
    public function getPeople(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $people = $connection->fetchAll(
            $connection->select()
                ->from(['user' => $this->resourceConnection->getTableName('admin_user')], ['username', 'firstname', 'lastname'])
                ->join(
                    ['role' => $this->resourceConnection->getTableName('authorization_role')],
                    'role.user_id = user.user_id AND role.role_type = \'U\'',
                    []
                )
                ->where('role.user_type = ?', UserContextInterface::USER_TYPE_ADMIN)
                ->where('role.parent_id IN (?)', array_keys($this->loadRoles()) ?: [0])
                ->where('user.is_active = 1')
                ->order(['user.firstname', 'user.lastname'])
        );
        $labels = [];
        foreach ($people as $person) {
            $labels[(string) $person['username']] = trim($person['firstname'] . ' ' . $person['lastname'])
                . ' (' . $person['username'] . ')';
        }
        return $labels;
    }

    /**
     * @return array<int, string> name by ID
     */
    private function loadRoles(): array
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->fetchPairs(
            $connection->select()
                ->distinct()
                ->from(['role' => $this->resourceConnection->getTableName('authorization_role')], ['role_id', 'role_name'])
                ->join(
                    ['rule' => $this->resourceConnection->getTableName('authorization_rule')],
                    'rule.role_id = role.role_id',
                    []
                )
                ->where('role.role_type = ?', 'G')
                ->where('role.user_type = ?', UserContextInterface::USER_TYPE_ADMIN)
                ->where('rule.resource_id IN (?)', self::PERMISSIONS)
                ->where('rule.permission = ?', 'allow')
        );
    }
}
