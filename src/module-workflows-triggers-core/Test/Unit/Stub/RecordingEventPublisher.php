<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Unit\Stub;

use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * EventPublisher stand-in: records publishes, optionally throwing to
 * exercise the observers' log-and-continue contract.
 */
class RecordingEventPublisher extends EventPublisher
{
    /** @var array<int, array{event: string, data: array}> */
    public array $published = [];

    /** @var int[] number of records of every publishAll() */
    public array $batches = [];

    /** @var int[] */
    public array $wantedNumbers = [];

    public function __construct(private readonly ?\Throwable $throws = null)
    {
    }

    public function publish(string $eventName, array $data): void
    {
        $this->published[] = ['event' => $eventName, 'data' => $data];
        if ($this->throws !== null) {
            throw $this->throws;
        }
    }

    public function publishAll(string $eventName, array $records): void
    {
        $this->batches[] = count($records);
        foreach ($records as $data) {
            $this->publish($eventName, $data);
        }
    }

    public function isUsed(string $eventName): bool
    {
        return true;
    }

    public function getWantedNumbers(string $eventName): array
    {
        return $this->wantedNumbers;
    }
}
