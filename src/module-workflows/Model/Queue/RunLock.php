<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

use Magento\Framework\Lock\LockManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Only one process works on a run at a time. The queue can deliver a message
 * twice, and LostRuns sends one again that may not be lost after all.
 */
class RunLock
{
    private const NAME = 'mageos_workflow_run_';

    /** The next part of a run is announced just before the current one ends */
    private const WAIT_SECONDS = 5;

    public function __construct(
        private readonly LockManagerInterface $lockManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Does nothing when another process has the run: that one finishes it.
     *
     * @param callable(): void $work
     */
    public function with(int $executionId, callable $work): void
    {
        $name = self::NAME . $executionId;
        if (!$this->lockManager->lock($name, self::WAIT_SECONDS)) {
            $this->logger->info(sprintf('Workflow execution %d is running already; message dropped', $executionId));
            return;
        }
        try {
            $work();
        } finally {
            $this->lockManager->unlock($name);
        }
    }
}
