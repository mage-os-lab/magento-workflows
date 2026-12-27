<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\Workflows\Api;

/**
 * An action whose settings decide which outputs later steps can use.
 * The palette still lists every possible output via getOutputFields().
 */
interface ConfiguredOutputInterface extends DescribesOutputInterface
{
    /**
     * @param array<string, mixed> $config
     * @return array<string, string> Available field names and labels for this step
     */
    public function getConfiguredOutputFields(array $config): array;
}
