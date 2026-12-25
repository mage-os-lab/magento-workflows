<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\Framework\Setup\Patch;

/**
 * Minimal shim for Magento\Framework\Setup\Patch\DataPatchInterface and its parents.
 */
interface DataPatchInterface
{
    public static function getDependencies();

    public function getAliases();

    public function apply();
}
