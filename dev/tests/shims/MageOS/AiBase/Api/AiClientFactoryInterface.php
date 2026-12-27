<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\AiBase\Api;

/** Standalone-runner shim, only what the tests use */
interface AiClientFactoryInterface
{
    public function create(?string $serviceCode = null, ?string $consumer = null): AiClientInterface;

    public function createById(string $serviceId, ?string $consumer = null): AiClientInterface;
}
