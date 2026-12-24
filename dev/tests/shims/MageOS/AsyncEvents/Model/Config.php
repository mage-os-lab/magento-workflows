<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\AsyncEvents\Model;

/**
 * Standalone-runner shim for mage-os/mageos-async-events (4.x) Model/Config:
 * an undeclared event yields an empty array.
 */
class Config
{
    public function get(string $key): array
    {
        return [];
    }
}
