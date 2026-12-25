<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs whose queue message got lost, so nothing would ever start or continue them.
 *
 * A broken broker or a purged queue loses messages, and so does a consumer that
 * is killed: the queue drops the message when it comes back. ResumeSweeper looks
 * after steps that were running at that moment, this class after runs that were
 * between two steps.
 *
 * For a day the messages are sent again, less and less often, because they may
 * just be waiting behind others. After that nobody expects the run any more: an
 * old order must not get its email out of the blue. The merchant decides about
 * those.
 */
class LostRuns
{
    private const TOPIC_EXECUTE = 'mageos.workflow.execute';
    private const TOPIC_RESUME = 'mageos.workflow.resume';

    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    private const AFTER_SECONDS = 600;
    /** ResumeSweeper has the same limit for steps that were running */
    public const UP_TO_SECONDS = 86400;
    private const BATCH_SIZE = 500;

    /** Rows from before the column existed only know when they were triggered */
    private const QUEUED_AT = 'COALESCE(run.queued_at, run.triggered_at)';

    /** By the ID alone, the database would go through all runs from the first one on */
    private const OLDEST_FIRST = ['run.triggered_at', 'run.execution_id'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly PublisherInterface $publisher,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Send the messages of recent runs again
     */
    public function deliverAgain(): void
    {
        $now = time();
        $connection = $this->resourceConnection->getConnection();
        $runs = $connection->fetchAll(
            $this->selectQueuedBefore($now - self::AFTER_SECONDS)
                ->where(self::QUEUED_AT . ' >= ?', $this->date($now - self::UP_TO_SECONDS))
                // As long again as it took until the last time: 10 minutes, 20, 40, ...
                ->where(
                    'run.redelivered_at IS NULL OR TIMESTAMPDIFF(SECOND, run.redelivered_at, ?)'
                    . ' >= TIMESTAMPDIFF(SECOND, ' . self::QUEUED_AT . ', run.redelivered_at)',
                    $this->date($now)
                )
                ->order(self::OLDEST_FIRST)
                ->limit(self::BATCH_SIZE)
        );
        foreach ($runs as $run) {
            $executionId = (int) $run['execution_id'];
            $before = $run['redelivered_at'];
            $unchanged = $before === null ? ['redelivered_at IS NULL'] : ['redelivered_at = ?' => $before];
            if (!$this->update($run, ['redelivered_at' => $this->date($now)], $unchanged)) {
                continue; // started, or another process was faster
            }
            try {
                $this->publish($run);
            } catch (\Throwable $e) {
                $this->update($run, ['redelivered_at' => $before]);
                $this->logger->error(
                    sprintf('Workflow execution %d could not be sent again: %s', $executionId, $e->getMessage()),
                    ['exception' => $e]
                );
                return; // the others would fail, too
            }
            $this->logger->warning(sprintf('Workflow execution %d was waiting for too long; sent again', $executionId));
        }
    }

    public function countOld(): int
    {
        return (int) $this->resourceConnection->getConnection()->fetchOne(
            $this->selectOld()->reset(Select::COLUMNS)->columns([new Expression('COUNT(*)')])
        );
    }

    /**
     * Runs that nothing starts by itself any more, oldest first
     *
     * @return array<int, array{
     *     execution_id: string,
     *     workflow_id: string,
     *     workflow_name: string,
     *     entity_type: ?string,
     *     entity_id: string,
     *     queued_at: string
     * }>
     */
    public function getOld(int $limit): array
    {
        return $this->resourceConnection->getConnection()->fetchAll(
            $this->selectOld()
                ->join(
                    ['workflow' => $this->resourceConnection->getTableName('mageos_workflow')],
                    'workflow.workflow_id = run.workflow_id',
                    ['workflow_name' => 'name']
                )
                ->order(self::OLDEST_FIRST)
                ->limit($limit)
        );
    }

    /**
     * Start or continue an old run after all
     *
     * @return bool false when it isn't waiting any more
     * @throws \Throwable when the queue can't be reached
     */
    public function start(int $executionId): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $run = $connection->fetchRow($this->selectOld()->where('run.execution_id = ?', $executionId));
        if (!$run || !$this->update(
            $run,
            ['queued_at' => $this->date(time()), 'redelivered_at' => null],
            ['COALESCE(queued_at, triggered_at) = ?' => $run['queued_at']]
        )) {
            return false;
        }
        try {
            $this->publish($run);
        } catch (\Throwable $e) {
            $this->update($run, ['queued_at' => $run['queued_at']]);
            throw $e;
        }
        return true;
    }

    private function selectOld(): Select
    {
        return $this->selectQueuedBefore(time() - self::UP_TO_SECONDS);
    }

    private function selectQueuedBefore(int $time): Select
    {
        $connection = $this->resourceConnection->getConnection();
        $steps = $connection->select()
            ->from(['step' => $this->resourceConnection->getTableName(self::STEP_TABLE)], [new Expression('1')])
            ->where('step.execution_id = run.execution_id');
        $isAtAStep = (clone $steps)
            ->where('step.status = ?', WorkflowExecutionStepInterface::STATUS_RUNNING)
            ->where('step.claimed_at >= ?', $this->date(time() - self::UP_TO_SECONDS));

        return $connection->select()
            ->from(
                ['run' => $this->resourceConnection->getTableName(self::EXECUTION_TABLE)],
                [
                    'execution_id', 'workflow_id', 'entity_type', 'entity_id', 'status', 'redelivered_at',
                    'queued_at' => new Expression(self::QUEUED_AT),
                    'has_steps' => new Expression('EXISTS (' . $steps . ')'),
                ]
            )
            ->where(
                $connection->quoteInto('run.status = ?', WorkflowExecutionInterface::STATUS_PENDING)
                . $connection->quoteInto(' OR (run.status = ?', WorkflowExecutionInterface::STATUS_RUNNING)
                . ' AND NOT EXISTS (' . $isAtAStep . '))'
            )
            ->where('run.mode = ?', WorkflowExecutionInterface::MODE_LIVE)
            ->where(self::QUEUED_AT . ' < ?', $this->date($time))
            // No run is queued before it was triggered, and this one has an index
            ->where('run.triggered_at < ?', $this->date($time));
    }

    /**
     * @param array<string, mixed> $run
     */
    private function publish(array $run): void
    {
        // A pending run with steps has just waited, and that wait still has to be closed
        $isAfterWait = $run['status'] === WorkflowExecutionInterface::STATUS_PENDING && $run['has_steps'];
        $this->publisher->publish(
            $isAfterWait ? self::TOPIC_RESUME : self::TOPIC_EXECUTE,
            (string) $run['execution_id']
        );
    }

    /**
     * @param array<string, mixed> $run
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    private function update(array $run, array $data, array $where = []): bool
    {
        return $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::EXECUTION_TABLE),
            $data,
            ['execution_id = ?' => (int) $run['execution_id'], 'status = ?' => $run['status']] + $where
        ) === 1;
    }

    private function date(int $time): string
    {
        return gmdate('Y-m-d H:i:s', $time);
    }
}
