<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace MageOS\Workflows\Model\Health;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Lifecycle\FormerOwners;
use MageOS\Workflows\Model\Queue\LostRuns;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Finds out why workflows don't run: no cron, no consumer, lost messages, events nobody sends
 * (docs/15-operations.md). For `bin/magento workflow:health` and the notice above the list.
 *
 * A check that fails itself is a warning, so that the others still say something.
 */
class HealthCheck
{
    public const STATUS_OK = 'ok';
    public const STATUS_WARN = 'warn';
    public const STATUS_FAIL = 'fail';

    public const CODE_QUEUE_BACKEND = 'queue_backend';
    public const CODE_QUEUE_MISMATCH = 'queue_mismatch';
    public const CODE_QUEUE_UNREACHABLE = 'queue_unreachable';
    public const CODE_CRON_ALIVE = 'cron_alive';
    public const CODE_SWEEPER_SCHEDULED = 'sweeper_scheduled';
    public const CODE_STUCK_EXECUTIONS = 'stuck_executions';
    public const CODE_OVERDUE_RESUMES = 'overdue_resumes';
    public const CODE_ASYNC_EVENTS_MODULE = 'async_events_module';
    public const CODE_TRIGGERS = 'triggers';
    public const CODE_LOST_RUNS = 'lost_runs';
    public const CODE_FORMER_OWNERS = 'former_owners';

    private const CRON_SCHEDULE_TABLE = 'cron_schedule';
    private const WORKFLOW_TABLE = 'mageos_workflow';
    private const EVENT_TOPIC = 'event.trigger';
    /** Magento\MysqlMq\Model\QueueManagement::MESSAGE_STATUS_NEW */
    private const UNREAD = 2;
    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const EXECUTION_STEP_TABLE = 'mageos_workflow_execution_step';

    private const SWEEPER_JOB_CODE = 'mageos_workflows_resume_sweeper';
    private const ASYNC_EVENTS_MODULE = 'MageOS_AsyncEvents';

    private const CRON_ALIVE_WINDOW_MINUTES = 15;
    private const SWEEPER_WINDOW_MINUTES = 30;
    private const STALE_THRESHOLD_MINUTES = 10;
    /** A lost message is sent again after 10 minutes, so only then the queue is to blame */
    private const PENDING_THRESHOLD_MINUTES = 15;
    private const LOST_THRESHOLD_MINUTES = 1440;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ModuleManager $moduleManager,
        private readonly LoggerInterface $logger,
        private readonly TriggerAvailability $triggerAvailability,
        private readonly EventQueue $eventQueue,
        private readonly LostRuns $lostRuns,
        private readonly FormerOwners $formerOwners
    ) {
    }

    /**
     * @return array<int, array{code: string, status: string, message: string, detail: string}>
     */
    public function runChecks(): array
    {
        $checks = [
            self::CODE_QUEUE_BACKEND => $this->checkQueueBackend(...),
            self::CODE_CRON_ALIVE => $this->checkCronAlive(...),
            self::CODE_SWEEPER_SCHEDULED => $this->checkSweeperScheduled(...),
            self::CODE_STUCK_EXECUTIONS => $this->checkStuckExecutions(...),
            self::CODE_LOST_RUNS => $this->checkLostRuns(...),
            self::CODE_OVERDUE_RESUMES => $this->checkOverdueResumes(...),
            self::CODE_ASYNC_EVENTS_MODULE => $this->checkAsyncEventsModule(...),
            self::CODE_TRIGGERS => $this->checkTriggers(...),
            self::CODE_FORMER_OWNERS => $this->checkFormerOwners(...),
        ];
        $results = [];
        foreach ($checks as $code => $check) {
            try {
                $results[] = $check();
            } catch (Throwable $e) {
                $this->logger->warning(
                    sprintf('Workflow health check %s failed: %s', $code, $e->getMessage()),
                    ['exception' => $e]
                );
                $results[] = $this->result(
                    $code,
                    self::STATUS_WARN,
                    'This check failed, see var/log. If the module is new, run setup:upgrade'
                );
            }
        }
        return $results;
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkQueueBackend(): array
    {
        $hasHost = $this->eventQueue->hasHost();
        $usesRabbitMq = $this->eventQueue->usesRabbitMq();
        if ($usesRabbitMq && !$hasHost) {
            return $this->result(
                self::CODE_QUEUE_BACKEND,
                self::STATUS_FAIL,
                'No RabbitMQ, but the installed mage-os/mageos-async-events needs it: event triggers will not fire. '
                . 'Configure RabbitMQ or update that package'
            );
        }
        if (!$this->eventQueue->connectionsMatch()) {
            return $this->result(
                self::CODE_QUEUE_MISMATCH,
                self::STATUS_FAIL,
                'The event.trigger publisher and event.trigger.consumer use different connections. '
                . 'Align queue settings for web, cron and consumers, clean the configuration cache and restart workers.'
            );
        }
        if ($usesRabbitMq) {
            return $this->checkRabbitMq();
        }

        $count = $this->countUnreadEvents();
        if ($count > 0) {
            return $this->reportUnreadEvents($count);
        }
        if ($hasHost) {
            return $this->result(self::CODE_QUEUE_BACKEND, self::STATUS_OK, 'RabbitMQ configured');
        }

        return $this->result(
            self::CODE_QUEUE_BACKEND,
            self::STATUS_WARN,
            'No RabbitMQ; ensure consumers use the db connection (see docs/15-operations.md) '
            . 'and cron runs consumers'
        );
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkRabbitMq(): array
    {
        $state = $this->eventQueue->getState();
        if (!$state['isReachable']) {
            return $this->result(
                self::CODE_QUEUE_UNREACHABLE,
                self::STATUS_FAIL,
                'RabbitMQ doesn\'t answer or has no queue for events: event triggers will not fire. Check '
                . 'queue/amqp in app/etc/env.php and run setup:upgrade, see var/log'
            );
        }
        $isUnread = $state['since'] !== null
            && $state['since'] <= time() - self::PENDING_THRESHOLD_MINUTES * 60;

        return $isUnread
            ? $this->reportUnreadEvents($state['waiting'])
            : $this->result(self::CODE_QUEUE_BACKEND, self::STATUS_OK, 'RabbitMQ delivers events');
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function reportUnreadEvents(int $count): array
    {
        return $this->result(
            self::CODE_QUEUE_BACKEND,
            self::STATUS_FAIL,
            sprintf(
                '%d event(s) waiting >%d min: the consumer %s is not running',
                $count,
                self::PENDING_THRESHOLD_MINUTES,
                EventQueue::CONSUMER
            ),
            (string) $count
        );
    }

    /**
     * Events in the MySQL queue that nobody has read for too long. No run exists for them yet, so no other check
     * sees them.
     */
    private function countUnreadEvents(): int
    {
        try {
            $connection = $this->resourceConnection->getConnection();
            $select = $connection->select()
                ->from(
                    ['status' => $this->resourceConnection->getTableName('queue_message_status')],
                    ['count' => new \Magento\Framework\DB\Sql\Expression('COUNT(*)')]
                )
                ->join(
                    ['message' => $this->resourceConnection->getTableName('queue_message')],
                    'message.id = status.message_id',
                    []
                )
                ->where('status.status = ?', self::UNREAD)
                ->where('status.updated_at < ?', $this->minutesAgo(self::PENDING_THRESHOLD_MINUTES))
                ->where('message.topic_name = ?', self::EVENT_TOPIC);
            return (int) $connection->fetchOne($select);
        } catch (Throwable $e) {
            $this->logger->warning(
                sprintf('Workflow health check queue_backend could not read the queue: %s', $e->getMessage()),
                ['exception' => $e]
            );
            return 0;
        }
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkCronAlive(): array
    {
        $count = $this->countRows(self::CRON_SCHEDULE_TABLE, [
            'scheduled_at >= ?' => $this->minutesAgo(self::CRON_ALIVE_WINDOW_MINUTES),
        ]);

        return $count > 0
            ? $this->result(self::CODE_CRON_ALIVE, self::STATUS_OK, 'Magento cron is running')
            : $this->result(self::CODE_CRON_ALIVE, self::STATUS_FAIL, 'Magento cron does not appear to be running');
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkSweeperScheduled(): array
    {
        $count = $this->countRows(self::CRON_SCHEDULE_TABLE, [
            'job_code = ?' => self::SWEEPER_JOB_CODE,
            'scheduled_at >= ?' => $this->minutesAgo(self::SWEEPER_WINDOW_MINUTES),
        ]);

        return $count > 0
            ? $this->result(self::CODE_SWEEPER_SCHEDULED, self::STATUS_OK, 'Resume sweeper cron job is scheduled')
            : $this->result(
                self::CODE_SWEEPER_SCHEDULED,
                self::STATUS_WARN,
                'Resume sweeper (mageos_workflows_resume_sweeper) has not run recently; '
                . 'the "default" cron group may not be running, or module cron has not been registered yet'
            );
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkStuckExecutions(): array
    {
        $count = $this->countRows(self::EXECUTION_TABLE, [
            'status = ?' => WorkflowExecutionInterface::STATUS_PENDING,
            'COALESCE(queued_at, triggered_at) < ?' => $this->minutesAgo(self::PENDING_THRESHOLD_MINUTES),
            'COALESCE(queued_at, triggered_at) >= ?' => $this->minutesAgo(self::LOST_THRESHOLD_MINUTES),
        ]);

        return $count === 0
            ? $this->result(self::CODE_STUCK_EXECUTIONS, self::STATUS_OK, 'No stuck pending executions')
            : $this->result(
                self::CODE_STUCK_EXECUTIONS,
                self::STATUS_FAIL,
                sprintf(
                    '%d execution(s) pending >%d min: a consumer (mageos.workflow.execute, mageos.workflow.resume) '
                    . 'is not running',
                    $count,
                    self::PENDING_THRESHOLD_MINUTES
                ),
                (string) $count
            );
    }

    /**
     * Runs that LostRuns leaves to the merchant.
     *
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkLostRuns(): array
    {
        $count = $this->lostRuns->countOld();

        return $count === 0
            ? $this->result(self::CODE_LOST_RUNS, self::STATUS_OK, 'No run is waiting for more than a day')
            : $this->result(
                self::CODE_LOST_RUNS,
                self::STATUS_WARN,
                sprintf(
                    '%d run(s) are waiting for more than a day and won\'t start on their own. Start or end them '
                    . 'above the list of workflows in the admin',
                    $count
                ),
                (string) $count
            );
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkOverdueResumes(): array
    {
        $connection = $this->resourceConnection->getConnection();
        // Of a run that is pending already, the step isn't overdue: see the other checks
        $count = (int) $connection->fetchOne(
            $connection->select()
                ->from(
                    ['step' => $this->resourceConnection->getTableName(self::EXECUTION_STEP_TABLE)],
                    [new Expression('COUNT(*)')]
                )
                ->join(
                    ['run' => $this->resourceConnection->getTableName(self::EXECUTION_TABLE)],
                    'run.execution_id = step.execution_id',
                    []
                )
                ->where('step.status = ?', WorkflowExecutionStepInterface::STATUS_WAITING)
                ->where('step.resume_at < ?', $this->minutesAgo(self::STALE_THRESHOLD_MINUTES))
                ->where('run.status = ?', WorkflowExecutionInterface::STATUS_WAITING)
        );

        return $count === 0
            ? $this->result(self::CODE_OVERDUE_RESUMES, self::STATUS_OK, 'No overdue delay resumes')
            : $this->result(
                self::CODE_OVERDUE_RESUMES,
                self::STATUS_FAIL,
                sprintf(
                    '%d step(s) overdue for resume >%d min: neither the mageos.workflow.resume consumer nor the '
                    . 'mageos_workflows_resume_sweeper cron job is processing delay steps',
                    $count,
                    self::STALE_THRESHOLD_MINUTES
                ),
                (string) $count
            );
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkAsyncEventsModule(): array
    {
        return $this->moduleManager->isEnabled(self::ASYNC_EVENTS_MODULE)
            ? $this->result(self::CODE_ASYNC_EVENTS_MODULE, self::STATUS_OK, 'MageOS_AsyncEvents module is enabled')
            : $this->result(
                self::CODE_ASYNC_EVENTS_MODULE,
                self::STATUS_FAIL,
                'MageOS_AsyncEvents module is disabled: event triggers will not fire'
            );
    }

    /**
     * Enabled workflows that look active but can never start.
     *
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkTriggers(): array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName(self::WORKFLOW_TABLE), ['name', 'trigger_type', 'trigger_ref'])
            ->where('status = ?', WorkflowInterface::STATUS_ENABLED)
            ->where('trigger_type IN (?)', [
                WorkflowInterface::TRIGGER_TYPE_EVENT,
                WorkflowInterface::TRIGGER_TYPE_SCHEDULE,
            ]);
        $dead = array_filter(
            $connection->fetchAll($select),
            fn (array $row): bool => !($row['trigger_type'] === WorkflowInterface::TRIGGER_TYPE_SCHEDULE
                ? $this->triggerAvailability->runsSchedules()
                : $this->triggerAvailability->isAvailable((string) $row['trigger_ref']))
        );

        if ($dead === []) {
            return $this->result(self::CODE_TRIGGERS, self::STATUS_OK, 'All enabled workflows can be triggered');
        }

        return $this->result(
            self::CODE_TRIGGERS,
            self::STATUS_FAIL,
            'No installed module starts: ' . implode(', ', array_map(
                static fn (array $row): string => sprintf('"%s" (%s)', $row['name'], $row['trigger_ref']),
                $dead
            )),
            implode(', ', array_column($dead, 'name'))
        );
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function checkFormerOwners(): array
    {
        $workflows = $this->formerOwners->getWorkflows();
        if ($workflows === []) {
            return $this->result(
                self::CODE_FORMER_OWNERS,
                self::STATUS_OK,
                'Whoever turned a workflow on may still do that'
            );
        }
        $names = implode(', ', array_map(
            static fn (array $workflow): string => sprintf(
                '"%s" (%s, %s)',
                $workflow['name'],
                $workflow['owner'],
                $workflow['hasLeft'] ? 'no active account' : 'no permission any more'
            ),
            $workflows
        ));
        return $this->result(
            self::CODE_FORMER_OWNERS,
            self::STATUS_WARN,
            'These workflows keep running, but whoever turned them on is gone or may no longer do that: ' . $names,
            (string) count($workflows)
        );
    }

    /**
     * @return array{code: string, status: string, message: string, detail: string}
     */
    private function result(string $code, string $status, string $message, string $detail = ''): array
    {
        return ['code' => $code, 'status' => $status, 'message' => $message, 'detail' => $detail];
    }

    /**
     * @param array<string, string> $where condition with a question mark => value
     */
    private function countRows(string $table, array $where): int
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName($table), [new Expression('COUNT(*)')]);
        foreach ($where as $condition => $value) {
            $select->where($condition, $value);
        }
        return (int) $connection->fetchOne($select);
    }

    private function minutesAgo(int $minutes): string
    {
        return gmdate('Y-m-d H:i:s', time() - $minutes * 60);
    }
}
