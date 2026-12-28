<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\ResourceModel\WorkflowExecution;

/**
 * Protects steps that must not happen twice, such as emails and refunds. The
 * queue delivers a step again when a consumer was killed, for example during a
 * deployment, which also empties the cache. That's why this is in the database.
 * The entries disappear with their run.
 */
class OnceGuard
{
    private const TABLE = 'mageos_workflow_once';

    /**
     * @param WorkflowExecution $resource
     */
    public function __construct(
        private readonly WorkflowExecution $resource
    ) {
    }

    /**
     * True the first time a run asks for this step, false afterwards
     *
     * For work outside the database: call it before you act. Afterwards nobody
     * knows whether an interrupted step got that far.
     *
     * @param ExecutionContextInterface $ctx
     * @param string $stepKey
     * @return bool
     */
    public function claim(ExecutionContextInterface $ctx, string $stepKey): bool
    {
        /** @var Mysql $connection */
        $connection = $this->resource->getConnection();

        return (bool)$connection->insertArray(
            $this->resource->getTable(self::TABLE),
            ['dedupe_key', 'execution_id'],
            [[$this->key($ctx, $stepKey), $ctx->getExecution()->getExecutionId()]],
            AdapterInterface::INSERT_IGNORE
        );
    }

    /**
     * Nothing happened after all, so the next delivery may try again
     *
     * @param ExecutionContextInterface $ctx
     * @param string $stepKey
     * @return void
     */
    public function release(ExecutionContextInterface $ctx, string $stepKey): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTable(self::TABLE),
            ['dedupe_key = ?' => $this->key($ctx, $stepKey)]
        );
    }

    /**
     * Change the database exactly once: after a crash either everything is stored or nothing
     *
     * @param ExecutionContextInterface $ctx
     * @param string $stepKey
     * @param callable $work
     * @return mixed what $work returns, null when the step has already done it
     * @throws \Throwable
     */
    public function once(ExecutionContextInterface $ctx, string $stepKey, callable $work)
    {
        // Through the resource model, so Magento's after-commit events run too
        $this->resource->beginTransaction();
        try {
            $result = $this->claim($ctx, $stepKey) ? $work() : null;
            $this->resource->commit();
        } catch (\Throwable $e) {
            $this->resource->rollBack();
            throw $e;
        }
        return $result;
    }

    /**
     * Key of the step in this run; hashed because MySQL doesn't tell "a" from "A"
     *
     * @param ExecutionContextInterface $ctx
     * @param string $stepKey
     * @return string
     */
    private function key(ExecutionContextInterface $ctx, string $stepKey): string
    {
        return sha1($ctx->getDedupeKey($stepKey));
    }
}
