<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Aggregation;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Starts the run of every digest that is due.
 *
 * It claims a digest with an atomic update, creates the run, writes its ID to the digest and only
 * then sends the message. After a crash in between, the next call finds the ID and sends the
 * message again instead of creating a second run.
 *
 * A digest over a time span with too few entries stays open for another span. One with a schedule
 * is dropped.
 */
class BatchFlusher
{
    public const TOPIC_EXECUTE = 'mageos.workflow.execute';

    /**
     * A `flushing` batch older than this (a crashed sweeper) is re-claimed.
     */
    public const FLUSH_GRACE_MINUTES = 5;

    public function __construct(
        private readonly BatchStoreInterface $store,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly BatchExecutionFactoryInterface $executionFactory,
        private readonly BatchContextBuilder $contextBuilder,
        private readonly WindowKeyCalculator $windowKeyCalculator,
        private readonly PublisherInterface $publisher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return int the number of batches flushed to an execution this pass
     */
    public function flush(): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $flushed = 0;

        foreach ($this->store->claimDueForFlush($now) as $batch) {
            $flushed += $this->process($batch) ? 1 : 0;
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - self::FLUSH_GRACE_MINUTES * 60);
        foreach ($this->store->reclaimStaleFlushing($cutoff) as $batch) {
            $flushed += $this->process($batch) ? 1 : 0;
        }

        return $flushed;
    }

    /**
     * @param array<string, mixed> $batch
     * @return bool true when a batch execution was published
     */
    private function process(array $batch): bool
    {
        $batchId = (int) $batch['batch_id'];
        $workflowId = (int) $batch['workflow_id'];

        try {
            $workflow = $this->workflowRepository->getById($workflowId);
        } catch (NoSuchEntityException $e) {
            $this->store->markFlushed($batchId);
            $this->logger->warning(sprintf('Batch flush skipped: workflow %d not found; batch %d closed', $workflowId, $batchId));
            return false;
        }

        $config = AggregationConfig::fromJson($workflow->getAggregation());
        $executionId = (int) ($batch['execution_id'] ?? 0);

        if ($executionId <= 0) {
            $isOn = in_array(
                $workflow->getStatus(),
                [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW],
                true
            );
            if (!$isOn || $config === null) {
                $this->store->markFlushed($batchId);
                $this->logger->info('batch_dropped_workflow_off', [
                    'workflow_id' => $workflowId,
                    'batch_id' => $batchId,
                ]);
                return false;
            }

            $count = $this->store->syncItemCount($batchId);
            if ($count < $config->getMinItems()) {
                $this->handleUnderMinimum($batch, $config, $count);
                return false;
            }

            $itemCap = $config->getItemCap();
            $items = $this->store->loadItems($batchId, $itemCap);
            $context = $this->contextBuilder->build(
                $count,
                $items,
                ['from' => $batch['opened_at'] ?? null, 'to' => $batch['flush_due_at'] ?? null],
                $itemCap
            );

            $executionId = $this->executionFactory->create($workflow, $context, (int) ($batch['store_id'] ?? 0));
            // Write-before-publish: the id is durable BEFORE the publish so a
            // retry re-publishes rather than re-creating.
            $this->store->recordExecution($batchId, $executionId);
        }

        try {
            $this->publisher->publish(self::TOPIC_EXECUTE, (string) $executionId);
        } catch (\Throwable $e) {
            // Leave the batch in `flushing` with its recorded execution id; the
            // stale-flushing re-claim retries and re-publishes the same one.
            $this->logger->error(sprintf(
                'Batch flush could not publish execution %d for batch %d: %s',
                $executionId,
                $batchId,
                $e->getMessage()
            ), ['exception' => $e]);
            return false;
        }

        $this->store->markFlushed($batchId);
        $this->logger->info('batch_flushed', [
            'workflow_id' => $workflowId,
            'batch_id' => $batchId,
            'execution_id' => $executionId,
        ]);
        return true;
    }

    /**
     * @param array<string, mixed> $batch
     */
    private function handleUnderMinimum(array $batch, AggregationConfig $config, int $count): void
    {
        $batchId = (int) $batch['batch_id'];
        if ($config->getWindowType() === AggregationConfig::WINDOW_INTERVAL) {
            // Carry items into the next window: re-open with a bumped due time.
            $window = $this->windowKeyCalculator->resolve($config, time());
            $this->store->carryOver($batchId, $window['flush_due_at']);
            $this->logger->debug('batch_carried_under_min', [
                'workflow_id' => (int) $batch['workflow_id'],
                'batch_id' => $batchId,
                'items' => $count,
            ]);
            return;
        }

        // Schedule mode: drop with a debug log.
        $this->store->markFlushed($batchId);
        $this->logger->debug('batch_dropped_under_min', [
            'workflow_id' => (int) $batch['workflow_id'],
            'batch_id' => $batchId,
            'items' => $count,
        ]);
    }
}
