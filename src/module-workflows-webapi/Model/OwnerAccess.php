<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsWebapi\Model;

use Magento\Authorization\Model\Acl\Role\User;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Authorization\PolicyInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Integration\Model\Integration;

/**
 * Check the current permissions of whoever switched this workflow on, even in a long-lived consumer.
 * The owner has a separate ACL instance so neither the integration nor the admin session lends it permissions.
 */
class OwnerAccess implements OwnerPermissionInterface
{
    private ?int $actingRole = null;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly PolicyInterface $policy,
        private readonly Builder $aclBuilder
    ) {
    }

    /**
     * Return the role for this call only. A workflow with no verifiable owner cannot make a live call.
     *
     * @throws LocalizedException
     */
    public function check(int $workflowId, Route $route): int
    {
        $roleId = $this->getRoleId($workflowId);
        if ($roleId === null) {
            throw new LocalizedException(__(
                'This API call needs an active workflow owner. Ask a manager to review the workflow and turn it on again.'
            ));
        }
        $this->aclBuilder->resetRuntimeAcl();
        foreach (array_merge(['MageOS_Workflows::enable'], $route->resources) as $resource) {
            if ($resource !== 'anonymous' && !$this->policy->isAllowed((string) $roleId, $resource)) {
                throw new LocalizedException(__(
                    'The workflow owner no longer has permission for this API call. Review the role before retrying.'
                ));
            }
        }
        return $roleId;
    }

    /**
     * Include permission checks the service makes inside the call, including those for individual fields.
     *
     * @template T
     * @param int $roleId
     * @param callable(): T $call
     * @return T
     */
    public function run(int $roleId, callable $call): mixed
    {
        $before = $this->actingRole;
        $this->actingRole = $roleId;
        try {
            return $call();
        } finally {
            $this->actingRole = $before;
            if ($before !== null && $before !== $roleId) {
                $this->aclBuilder->resetRuntimeAcl();
            }
        }
    }

    public function isAllowed(string $resource): bool
    {
        return $this->actingRole !== null && $this->policy->isAllowed((string) $this->actingRole, $resource);
    }

    private function getRoleId(int $workflowId): ?int
    {
        $db = $this->resource->getConnection();
        $owner = $db->fetchRow(
            $db->select()->from(
                $this->resource->getTableName('mageos_workflow'),
                ['enabled_by_id', 'enabled_by_integration_id']
            )->where('workflow_id = ?', $workflowId)
        );
        // An older workflow may have no owner. An ambiguous row must not borrow either identity.
        if (!$owner || count(array_filter($owner)) !== 1) {
            return null;
        }
        $role = $db->select()
            ->from(['role' => $this->resource->getTableName('authorization_role')], ['role_id'])
            ->where('role.role_type = ?', User::ROLE_TYPE);
        if ($owner['enabled_by_id'] !== null) {
            $role->joinInner(
                ['owner' => $this->resource->getTableName('admin_user')],
                'owner.user_id = role.user_id',
                []
            )->where('role.user_type = ?', UserContextInterface::USER_TYPE_ADMIN)
                ->where('role.user_id = ?', (int) $owner['enabled_by_id'])
                ->where('owner.is_active = ?', 1);
        } else {
            $role->joinInner(
                ['owner' => $this->resource->getTableName('integration')],
                'owner.integration_id = role.user_id',
                []
            )->where('role.user_type = ?', UserContextInterface::USER_TYPE_INTEGRATION)
                ->where('role.user_id = ?', (int) $owner['enabled_by_integration_id'])
                ->where('owner.status = ?', Integration::STATUS_ACTIVE);
        }
        $ids = $db->fetchCol($role->limit(2));
        return count($ids) === 1 ? (int) $ids[0] : null;
    }
}
