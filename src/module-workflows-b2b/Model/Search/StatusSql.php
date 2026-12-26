<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model\Search;

/**
 * Turns a status number into its name inside the database
 */
class StatusSql
{
    /**
     * @param array<int, string> $names
     */
    public static function name(string $column, array $names): string
    {
        $cases = '';
        foreach ($names as $number => $name) {
            $cases .= " WHEN $number THEN '$name'";
        }
        return "(CASE $column$cases END)";
    }
}
