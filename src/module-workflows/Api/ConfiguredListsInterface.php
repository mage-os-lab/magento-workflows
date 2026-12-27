<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * A configured result can include lists of values or rows whose columns the
 * editor should know before any sample data is available.
 */
interface ConfiguredListsInterface extends ConfiguredOutputInterface
{
    /**
     * @param array<string, mixed> $config
     * @return array<string, string[]> List field => columns, empty for scalar items
     */
    public function getConfiguredLists(array $config): array;
}
