<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\Authorization;

use MageOS\WorkflowsApprovals\Api\ApprovalAuthorizationInterface;

/**
 * Nobody can decide approvals that belong to a role. Not used by default, a shop
 * can choose it instead of RoleTableAuthorization in its di.xml.
 */
class DenyRoleAuthorization implements ApprovalAuthorizationInterface
{
    public function actorHoldsRole(string $actorType, string $actorId, string $role): bool
    {
        return false;
    }
}
