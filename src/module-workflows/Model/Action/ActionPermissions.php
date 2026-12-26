<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\Workflows\Model\Action;

use MageOS\Workflows\Api\AdditionalPermissionsInterface;

/**
 * Use the same combination in the editor, when saving and when reading results.
 */
class ActionPermissions
{
    /**
     * @param callable(string): bool $allowed
     */
    public static function allows(object $action, ?string $resource, callable $allowed): bool
    {
        if ($resource !== null && !$allowed($resource)) {
            return false;
        }
        if ($action instanceof AdditionalPermissionsInterface) {
            foreach ($action->getAdditionalPermissions() as $extra) {
                if (!$allowed($extra)) {
                    return false;
                }
            }
        }
        return true;
    }
}
