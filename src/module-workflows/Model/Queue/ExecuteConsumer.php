<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

use MageOS\Workflows\Model\Engine\Executor;
use Psr\Log\LoggerInterface;

/**
 * Consumer for the mageos.workflow.execute topic. Payload is the execution id
 * as a string. Terminal failures are handled inside the Executor (execution
 * marked failed, message acked); anything escaping it is retryable and is
 * rethrown so the queue redelivers.
 */
class ExecuteConsumer
{
    public function __construct(
        private readonly Executor $executor,
        private readonly LoggerInterface $logger,
        private readonly EntityCacheCleaner $entityCacheCleaner,
        private readonly RetryLater $retryLater,
        private readonly RunLock $runLock
    ) {
    }

    /**
     * A failure that may go away is tried again later, see RetryLater
     */
    public function process(string $executionId): void
    {
        $this->runLock->with((int) $executionId, fn () => $this->execute($executionId));
    }

    private function execute(string $executionId): void
    {
        $this->entityCacheCleaner->clean();
        try {
            $this->executor->execute((int) $executionId);
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Workflow execution %s hit a retryable failure: %s', $executionId, $e->getMessage()),
                ['exception' => $e]
            );
            $this->retryLater->handle((int) $executionId, $e);
        }
    }
}
