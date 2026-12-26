<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Engine\WorkflowChain;

/**
 * Remembers which workflows changed the stock of a product. The cron job that
 * finds the change later can't know it, and a workflow could start itself again
 * every minute.
 */
class StockChangeOrigin
{
    /** Leaves time for the index. After that the next change is somebody else's */
    private const VALID_SECONDS = 600;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly WorkflowChain $workflowChain
    ) {
    }

    /**
     * Call it before a workflow changes the stock
     */
    public function remember(int $productId): void
    {
        $chain = $this->workflowChain;
        if ($chain->get() !== []) {
            $this->resourceConnection->getConnection()->update(
                $this->resourceConnection->getTableName(StockChangeDetector::STATE_TABLE),
                ['changed_by' => time() . ':' . implode(',', $chain->get()) . ':' . $chain->getRoot()],
                ['product_id = ?' => $productId]
            );
        }
    }

    /**
     * Publish a change as the consequence of the workflows that made it
     *
     * @param string|null $changedBy as stored by remember()
     */
    public function follow(?string $changedBy, callable $publish): void
    {
        [$time, $workflowIds, $root] = explode(':', (string) $changedBy, 3) + [1 => '', 2 => ''];
        $isRecent = (int) $time > time() - self::VALID_SECONDS && $workflowIds !== '';
        $this->workflowChain->follow(
            $isRecent ? array_map('intval', explode(',', $workflowIds)) : [],
            $publish,
            $isRecent && $root !== '' ? $root : null
        );
    }
}
