<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

/**
 * Read the current owner's permissions without exposing the methods that set the acting role.
 * Keep this proxy surface small. Magento 2.4.5 cannot generate a proxy for run()'s mixed return type.
 */
interface OwnerPermissionInterface
{
    /**
     * Check the current workflow owner, denying access outside the scope of an API call.
     */
    public function isAllowed(string $resource): bool;
}
