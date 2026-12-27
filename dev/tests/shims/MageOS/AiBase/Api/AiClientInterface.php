<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\AiBase\Api;

use MageOS\AiBase\Api\Data\ChatRequestInterface;
use MageOS\AiBase\Api\Data\ChatResponseInterface;

/** Standalone-runner shim, only what the tests use */
interface AiClientInterface
{
    public function chat(ChatRequestInterface $request, array $options = []): ChatResponseInterface;

    public function streamChat(ChatRequestInterface $request, array $options = []): \Generator;
}
