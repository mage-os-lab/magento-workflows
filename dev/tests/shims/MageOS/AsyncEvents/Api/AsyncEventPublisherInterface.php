<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\AsyncEvents\Api;

/**
 * Minimal shim, see dev/tests/shims/README.md
 */
interface AsyncEventPublisherInterface
{
    public function publish(string $eventName, array $data, int $storeId): void;
}
