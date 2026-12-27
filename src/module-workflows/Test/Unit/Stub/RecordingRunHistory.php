<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Execution\RunHistory;

/**
 * Keeps what the engine adds to the history of runs
 */
class RecordingRunHistory extends RunHistory
{
    /** @var array<int, array{0: int[], 1: string, 2: ?string, 3: ?string, 4: ?string}> */
    public array $events = [];

    public function __construct()
    {
    }

    public function add(
        array $executionIds,
        string $type,
        ?string $author = null,
        ?string $stepKey = null,
        ?string $message = null
    ): void {
        $this->events[] = [$executionIds, $type, $author, $stepKey, $message];
    }
}
