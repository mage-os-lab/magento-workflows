<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Stub;

use MageOS\AiBase\Api\Data\ChatMessageInterface;
use MageOS\AiBase\Api\Data\ChatRequestInterface;
use MageOS\AiBase\Api\Data\ChatResponseInterface;
use MageOS\AiBase\Api\Data\ToolCallInterface;

/**
 * An empty request that is also its own builder
 */
class ChatRequestStub implements ChatRequestInterface
{
    /**
     * @param array<int, mixed> $arguments
     */
    public function __call(string $name, array $arguments): self
    {
        return $this;
    }

    public function getMessages(): array
    {
        return [];
    }

    public function getTools(): array
    {
        return [];
    }

    public function withMessage(ChatMessageInterface $message): ChatRequestInterface
    {
        return $this;
    }

    public function withAssistantTurn(ChatResponseInterface $response): ChatRequestInterface
    {
        return $this;
    }

    public function withToolResult(ToolCallInterface $toolCall, string $result): ChatRequestInterface
    {
        return $this;
    }
}
