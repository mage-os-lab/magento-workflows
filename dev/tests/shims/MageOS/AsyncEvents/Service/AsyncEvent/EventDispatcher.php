<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\AsyncEvents\Service\AsyncEvent;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class EventDispatcher
{
    public function dispatch(string $eventName, mixed $output, int $storeId = 0): void
    {
    }
}
