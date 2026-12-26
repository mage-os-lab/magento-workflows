<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\Workflows\Api;

/**
 * An action can combine records from more than one restricted area.
 * Every permission is required in addition to the action's own permission.
 */
interface AdditionalPermissionsInterface
{
    /** @return string[] */
    public function getAdditionalPermissions(): array;
}
