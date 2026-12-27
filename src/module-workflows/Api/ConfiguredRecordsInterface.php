<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/** A Get step can offer a different set of columns for each query. */
interface ConfiguredRecordsInterface extends ReturnsRecordsInterface
{
    /**
     * @param array<string, mixed> $config
     * @return array<string, string> Available column codes and labels
     */
    public function getConfiguredRecordFields(array $config): array;
}
