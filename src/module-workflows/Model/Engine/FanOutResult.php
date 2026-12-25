<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

/**
 * How many related records got a run of their own:
 *
 *  - dispatched: runs that were created
 *  - skipped: records without a run, because of an error or because they have one
 *    already. An event that is delivered twice ends up here.
 *  - truncated: there were more records than allowed
 */
class FanOutResult
{
    public function __construct(
        private readonly int $dispatched,
        private readonly int $skipped,
        private readonly bool $truncated
    ) {
    }

    public function getDispatched(): int
    {
        return $this->dispatched;
    }

    public function getSkipped(): int
    {
        return $this->skipped;
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    /**
     * @return array{dispatched: int, skipped: int, truncated: bool}
     */
    public function toArray(): array
    {
        return [
            'dispatched' => $this->dispatched,
            'skipped' => $this->skipped,
            'truncated' => $this->truncated,
        ];
    }
}
