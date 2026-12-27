<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

/**
 * What the fields of ActionMetadataInterface::getConfigForm() mean for the settings of a step
 */
class ConfigForm
{
    /**
     * Does the field matter with these settings? ("depends")
     *
     * @param array<string, mixed> $field
     * @param array<string, mixed> $config
     */
    public static function isShown(array $field, array $config): bool
    {
        foreach ((array) ($field['depends'] ?? []) as $name => $values) {
            if (!in_array((string) ($config[$name] ?? ''), array_map('strval', (array) $values), true)) {
                return false;
            }
        }
        return true;
    }
}
