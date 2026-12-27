<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\AiBase\Api\Data;

/** Standalone-runner shim, only what the tests use */
interface ChatResponseInterface
{
    public function getText(): string;

    public function getFinishReason(): ?FinishReason;
}
