<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Api;

/**
 * Whether somebody belongs to the role an approval asks for. Asked when the
 * decision is made, from the admin and from REST.
 *
 * @api
 */
interface ApprovalAuthorizationInterface
{
    /**
     * @param string $actorType 'admin' | 'integration'
     * @param string $actorId the admin user id / integration id
     * @param string $role the required role code
     * @return bool true only when the actor demonstrably holds the role
     */
    public function actorHoldsRole(string $actorType, string $actorId, string $role): bool;
}
