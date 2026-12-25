<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Unit\Stub;

/**
 * Connection stand-in with a transaction and the events somebody listens to.
 */
class FakeConnection
{
    public int $transactionLevel = 0;

    private string $event = '';

    private bool $onlyDigests = false;

    /**
     * @param string[] $usedEvents
     * @param string[] $digestEvents events of digests that also want what an import changes
     */
    public function __construct(private readonly array $usedEvents = [], private readonly array $digestEvents = [])
    {
    }

    public function getTransactionLevel(): int
    {
        return $this->transactionLevel;
    }

    public function select(): self
    {
        $this->onlyDigests = false;
        return $this;
    }

    public function from(string|array $table, array $columns): self
    {
        return $this;
    }

    public function joinLeft(array $table, string $on, array $columns): self
    {
        return $this;
    }

    public function where(string $condition, mixed $value = null): self
    {
        if (str_starts_with($condition, 's.event_name')) {
            $this->event = $value;
        }
        $this->onlyDigests = $this->onlyDigests || str_contains($condition, 'aggregate_suppressed_events');
        return $this;
    }

    public function limit(int $count): self
    {
        return $this;
    }

    public function fetchOne(self $select): string|false
    {
        $events = $select->onlyDigests ? $this->digestEvents : $this->usedEvents;
        return in_array($select->event, $events, true) ? '1' : false;
    }
}
