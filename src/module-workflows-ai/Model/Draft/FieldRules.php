<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

/**
 * Settings an AI never fills in: keys and passwords, and the switch that
 * confirms a dangerous step. Only a person can do that.
 */
class FieldRules
{
    private const NOT_FOR_AI = ['confirm'];

    /**
     * @param array<string, mixed> $field of a config form
     */
    public static function isForAi(array $field): bool
    {
        return empty($field['local_only'])
            && ($field['type'] ?? '') !== 'secret'
            && !in_array($field['name'] ?? '', self::NOT_FOR_AI, true);
    }
}
