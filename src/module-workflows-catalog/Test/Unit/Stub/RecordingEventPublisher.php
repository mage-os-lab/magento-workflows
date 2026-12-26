<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Stub;

use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Remembers what was published
 */
class RecordingEventPublisher extends EventPublisher
{
    /** @var array<int, array{event: string, data: array}> */
    public array $published = [];

    /** @var string[]|null events with a listener, null = all */
    public ?array $used = null;

    public function __construct()
    {
    }

    public function publish(string $eventName, array $data): void
    {
        $this->published[] = ['event' => $eventName, 'data' => $data];
    }

    public function publishAll(string $eventName, array $records): void
    {
        foreach (!$this->isUsed($eventName) ? [] : $records as $data) {
            $this->publish($eventName, $data);
        }
    }

    public function publishUpstream(string $eventName, array $arguments): void
    {
        $this->publishAll($eventName, $arguments);
    }

    /**
     * @return array<int, array{event: string, data: array}> published entries for one event name
     */
    public function only(string $eventName): array
    {
        return array_values(array_filter($this->published, static fn (array $p): bool => $p['event'] === $eventName));
    }

    /**
     * @return string[] published event names, in order
     */
    public function eventNames(): array
    {
        return array_map(static fn (array $p): string => $p['event'], $this->published);
    }

    public function isUsed(string $eventName): bool
    {
        return $this->used === null || in_array($eventName, $this->used, true);
    }
}
