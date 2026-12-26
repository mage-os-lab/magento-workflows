<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Stub;

use MageOS\AiBase\Api\AiClientInterface;
use MageOS\AiBase\Api\Data\ChatRequestInterface;
use MageOS\AiBase\Api\Data\ChatResponseInterface;

class AiClientStub implements AiClientInterface
{
    /**
     * @param \Closure(): array{0: string, 1: \MageOS\AiBase\Api\Data\FinishReason} $handler
     */
    public function __construct(private readonly \Closure $handler)
    {
    }

    public function chat(ChatRequestInterface $request, array $options = []): ChatResponseInterface
    {
        return new ChatResponseStub(...($this->handler)());
    }

    public function streamChat(ChatRequestInterface $request, array $options = []): \Generator
    {
        $answer = $this->chat($request, $options);
        yield 'piece';

        return $answer;
    }

    public function complete(string $prompt, array $options = []): string
    {
        return $this->chat(new ChatRequestStub())->getText();
    }

    public function getServiceCode(): string
    {
        return 'stub';
    }

    public function getServiceId(): string
    {
        return '1';
    }

    public function getModel(): string
    {
        return 'stub-1';
    }

    public function getConsumer(): string
    {
        return 'test';
    }
}
