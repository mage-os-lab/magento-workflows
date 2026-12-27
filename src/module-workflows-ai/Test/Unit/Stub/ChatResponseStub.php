<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Stub;

use MageOS\AiBase\Api\Data\ChatResponseInterface;
use MageOS\AiBase\Api\Data\FinishReason;
use MageOS\AiBase\Api\Data\TokenUsageInterface;

class ChatResponseStub implements ChatResponseInterface
{
    public function __construct(private readonly string $text, private readonly FinishReason $reason)
    {
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getFinishReason(): ?FinishReason
    {
        return $this->reason;
    }

    public function getToolCalls(): array
    {
        return [];
    }

    public function hasToolCalls(): bool
    {
        return false;
    }

    public function getUsage(): ?TokenUsageInterface
    {
        return null;
    }

    public function getRawFinishReason(): ?string
    {
        return $this->reason->value;
    }

    public function getReasoning(): array
    {
        return [];
    }
}
