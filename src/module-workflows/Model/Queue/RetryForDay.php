<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

/**
 * A step that asks for it is tried again for a day instead of three times, after a retryable
 * response and after an exception.
 * The clock starts on the first request, even when the queue falls behind.
 */
class RetryForDay extends \RuntimeException
{
    public const SECONDS = 86400;

    public function __construct(string $message, private readonly int $deadline, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /**
     * Follow the usual delays, then retry every two hours. Leave five minutes
     * for the last message to reach a consumer. Never spin near the deadline.
     */
    public function nextAttempt(int $attempts, int $now): ?int
    {
        $last = $this->deadline - 300;
        if ($now >= $last || $attempts >= 14) {
            return null;
        }
        $minutes = RetryLater::WAIT_MINUTES[$attempts] ?? 120;
        return min($last, $now + 60 * $minutes);
    }
}
