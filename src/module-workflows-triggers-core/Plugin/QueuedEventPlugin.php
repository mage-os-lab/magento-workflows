<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Plugin;

use MageOS\AsyncEvents\Model\AsyncEventTriggerHandler;
use MageOS\AsyncEvents\Service\AsyncEvent\EventDispatcher;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use Psr\Log\LoggerInterface;

/**
 * Restores the workflow chain and the suppression of a queued event and delivers
 * the data of our own events as published, instead of loading the record behind them.
 */
class QueuedEventPlugin
{
    public function __construct(
        private readonly EventDispatcher $eventDispatcher,
        private readonly WorkflowChain $workflowChain,
        private readonly EntityCacheCleaner $entityCacheCleaner,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     *
     * @param array<int|string, mixed> $queueMessage
     */
    public function aroundProcess(
        AsyncEventTriggerHandler $subject,
        callable $proceed,
        array $queueMessage
    ): void {
        // The consumer runs for hours, and a fan-out loads the records it starts runs for
        $this->entityCacheCleaner->clean();
        $arguments = json_decode((string) ($queueMessage[1] ?? ''), true);
        $data = $arguments[EventPublisher::KEY_DATA] ?? null;

        $deliver = fn () => $this->workflowChain->follow(
            (array) ($arguments[EventPublisher::KEY_CHAIN] ?? []),
            function () use ($proceed, $queueMessage, $data): void {
                if (is_array($data)) {
                    $this->deliver((string) $queueMessage[0], $data);
                } else {
                    $proceed($queueMessage);
                }
            },
            $arguments[EventPublisher::KEY_ROOT] ?? null
        );
        empty($arguments[EventPublisher::KEY_SUPPRESSED]) ? $deliver() : WorkflowSuppression::scope($deliver);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function deliver(string $eventName, array $data): void
    {
        try {
            $this->eventDispatcher->dispatch($eventName, $data);
        } catch (\Exception $exception) {
            $this->logger->critical(
                sprintf('Event %s could not be delivered: %s', $eventName, $exception->getMessage()),
                ['exception' => $exception]
            );
        }
    }
}
