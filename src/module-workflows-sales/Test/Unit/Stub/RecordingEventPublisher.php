<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Records what is published, and can be told to fail
 */
class RecordingEventPublisher extends EventPublisher
{
    /** @var array<int, array{0:string, 1:array}> [event name, payload] of SUCCESSFUL publishes */
    public array $published = [];

    /** @var int publish() invocations, including failed ones */
    public int $attempts = 0;

    /** @var \Throwable|null when set, every publish() throws it */
    public ?\Throwable $failWith = null;

    public function __construct()
    {
    }

    public function publish(string $eventName, array $data): void
    {
        $this->attempts++;
        if ($this->failWith !== null) {
            throw $this->failWith;
        }
        $this->published[] = [$eventName, $data];
    }
}
