<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\OnceGuard;

/**
 * Remembers steps in memory
 */
class FakeOnceGuard extends OnceGuard
{
    /** @var array<string, true> */
    public array $claimed = [];

    public function __construct()
    {
    }

    public function claim(ExecutionContextInterface $ctx, string $stepKey): bool
    {
        $isFirst = !isset($this->claimed[$ctx->getDedupeKey($stepKey)]);
        $this->claimed[$ctx->getDedupeKey($stepKey)] = true;
        return $isFirst;
    }

    public function release(ExecutionContextInterface $ctx, string $stepKey): void
    {
        unset($this->claimed[$ctx->getDedupeKey($stepKey)]);
    }

    public function once(ExecutionContextInterface $ctx, string $stepKey, callable $work)
    {
        $before = $this->claimed;
        try {
            return $this->claim($ctx, $stepKey) ? $work() : null;
        } catch (\Throwable $e) {
            $this->claimed = $before;
            throw $e;
        }
    }
}
