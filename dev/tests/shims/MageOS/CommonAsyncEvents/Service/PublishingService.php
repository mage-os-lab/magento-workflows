<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\CommonAsyncEvents\Service;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
class PublishingService
{
    public function publish(string $eventName, array $arguments): void
    {
    }
}
