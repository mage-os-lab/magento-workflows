<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Service;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Model\CallbackPool;

/**
 * Runs a callback once the current database transaction is committed, or right
 * away without one. A rollback drops it.
 */
class AfterCommit
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function run(callable $callback): void
    {
        $connection = $this->resourceConnection->getConnection();
        if ($connection->getTransactionLevel() === 0) {
            $callback();
            return;
        }
        // Executed by \Magento\Framework\Model\ExecuteCommitCallbacks
        CallbackPool::attach(spl_object_hash($connection), $callback);
    }
}
