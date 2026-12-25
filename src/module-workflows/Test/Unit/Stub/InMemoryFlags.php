<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\FlagManager;

class InMemoryFlags extends FlagManager
{
    /** @var array<string, mixed> */
    public array $flags = [];

    public function __construct()
    {
    }

    public function getFlagData($code)
    {
        return $this->flags[$code] ?? null;
    }

    public function saveFlag($code, $value)
    {
        $this->flags[$code] = $value;
        return true;
    }
}
