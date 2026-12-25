<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Integration;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\AsyncEvents\Api\AsyncEventPublisherInterface;
use MageOS\WorkflowsTriggersCore\Service\AfterCommit;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Keeps what EventPublisher sends in $this->queue->events. For tests with @magentoAppIsolation.
 */
trait RecordsEvents
{
    private object $queue;

    private function recordEvents(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->queue = new class implements AsyncEventPublisherInterface {
            /** @var array<int, array<string, mixed>> */
            public array $events = [];

            public function publish(string $eventName, array $data, int $storeId): void
            {
                $this->events[] = ($data[EventPublisher::KEY_DATA] ?? $data) + ['event' => $eventName];
            }
        };
        // The test itself is a transaction that is never committed
        $now = new class extends AfterCommit {
            // phpcs:ignore Magento2.CodeAnalysis.EmptyBlock.DetectedFunction
            public function __construct()
            {
            }

            public function run(callable $callback): void
            {
                $callback();
            }
        };
        foreach ([AsyncEventPublisherInterface::class => $this->queue, AfterCommit::class => $now] as $type => $double) {
            $objectManager->addSharedInstance($double, get_class($double), true);
            $objectManager->configure(['preferences' => [$type => get_class($double)]]);
        }
        $objectManager->removeSharedInstance(EventPublisher::class);
    }
}
