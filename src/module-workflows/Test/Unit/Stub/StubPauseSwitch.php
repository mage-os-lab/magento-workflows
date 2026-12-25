<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Suppression\PauseSwitch;

class StubPauseSwitch extends PauseSwitch
{
    public function __construct(public bool $isPaused = false)
    {
    }

    public function isPaused(): bool
    {
        return $this->isPaused;
    }
}
