<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Test\Unit\Stub;

use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\WorkflowsAi\Model\Provider;

/**
 * Replies with what the test prepared and remembers what it was asked
 */
class ProviderStub extends Provider
{
    /** @var array<int, array{instructions: string, messages: array<int, array{role: string, text: string}>}> */
    public array $requests = [];
    public bool $isAvailable = true;
    public bool $isAllowed = true;

    /**
     * @param array<int, string|ServiceException> $replies
     */
    public function __construct(public array $replies = [])
    {
    }

    public function isAvailable(): bool
    {
        return $this->isAvailable;
    }

    public function isAllowed(): bool
    {
        return $this->isAllowed;
    }

    public function getSetupHint(): string
    {
        return $this->isAvailable ? '' : 'No AI provider is set up.';
    }

    public function ask(string $instructions, array $messages, int $maxTokens, ?int $seconds = null): string
    {
        $this->requests[] = ['instructions' => $instructions, 'messages' => $messages];
        $reply = array_shift($this->replies) ?? throw new \LogicException('Nobody expected this question');

        return $reply instanceof ServiceException ? throw $reply : $reply;
    }
}
