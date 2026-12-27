<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\_files;

use MageOS\Workflows\Model\Engine\Dispatcher;

/** Drive the real dispatcher across a minute boundary without sleeping. */
class TimedDispatcher extends Dispatcher
{
    public int $timestamp = 1800000059;

    protected function now(): int
    {
        return $this->timestamp;
    }
}
