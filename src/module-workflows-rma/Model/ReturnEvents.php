<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Model;

use MageOS\WorkflowsTriggersCore\Service\AfterCommit;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes the events of a return once it is complete.
 */
class ReturnEvents
{
    /** @var array<int, array{0: string[], 1: int}>|null */
    private ?array $held = null;

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly AfterCommit $afterCommit,
        private readonly ReturnPayload $returnPayload
    ) {
    }

    /**
     * @param string[] $events
     */
    public function publish(array $events, int $returnId): void
    {
        if ($this->held !== null) {
            $this->held[] = [$events, $returnId];
            return;
        }
        $this->afterCommit->run(function () use ($events, $returnId): void {
            foreach ($events as $event) {
                $this->eventPublisher->publishSafely($event, fn () => $this->returnPayload->build($returnId));
            }
        });
    }

    /**
     * Keeps the events back until $save is done, for code that saves a return
     * and its items without a transaction
     */
    public function hold(callable $save): mixed
    {
        $this->held = [];
        try {
            return $save();
        } finally {
            $this->release();
        }
    }

    private function release(): void
    {
        $held = $this->held ?? [];
        $this->held = null;
        foreach ($held as [$events, $returnId]) {
            $this->publish($events, $returnId);
        }
    }
}
