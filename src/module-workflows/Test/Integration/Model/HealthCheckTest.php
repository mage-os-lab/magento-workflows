<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\MessageQueue\Consumer\Config\ConsumerConfigItemInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfigInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConfigItemInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConnectionInterface;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfigInterface;
use Magento\Framework\ObjectManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionStepInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Health\EventQueue;
use MageOS\Workflows\Model\Health\HealthCheck;
use MageOS\Workflows\Model\Queue\LostRuns;
use MageOS\Workflows\Model\WorkflowFactory;
use MageOS\Workflows\Test\Unit\Stub\ArrayCache;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Each check that reads the database, with and without what it is there to find. The queue and the
 * modules of an installation can't be changed here, so for those only the form of the answer counts.
 *
 * @magentoDbIsolation enabled
 */
class HealthCheckTest extends TestCase
{
    private HealthCheck $healthCheck;
    private ResourceConnection $resourceConnection;
    private WorkflowRepositoryInterface $workflowRepository;
    private WorkflowFactory $workflowFactory;

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->healthCheck = $objectManager->get(HealthCheck::class);
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
        $this->workflowRepository = $objectManager->get(WorkflowRepositoryInterface::class);
        $this->workflowFactory = $objectManager->get(WorkflowFactory::class);

        // Deterministic baseline: no cron_schedule rows in this transaction,
        // so cron_alive / sweeper_scheduled start from a known "nothing has
        // run" state regardless of what a real cron daemon may have written
        // outside of this test's isolation.
        $this->clearCronSchedule();
    }

    public function testRunChecksReturnsAllCodesInDeclaredOrder(): void
    {
        $checks = $this->healthCheck->runChecks();

        $codes = array_column($checks, 'code');
        $this->assertSame([
            HealthCheck::CODE_QUEUE_BACKEND,
            HealthCheck::CODE_CRON_ALIVE,
            HealthCheck::CODE_SWEEPER_SCHEDULED,
            HealthCheck::CODE_STUCK_EXECUTIONS,
            HealthCheck::CODE_LOST_RUNS,
            HealthCheck::CODE_OVERDUE_RESUMES,
            HealthCheck::CODE_ASYNC_EVENTS_MODULE,
            HealthCheck::CODE_TRIGGERS,
            HealthCheck::CODE_FORMER_OWNERS,
        ], $codes);

        foreach ($checks as $check) {
            $this->assertContains(
                $check['status'],
                [HealthCheck::STATUS_OK, HealthCheck::STATUS_WARN, HealthCheck::STATUS_FAIL],
                $check['code'] . ': status must be one of ok/warn/fail'
            );
            $this->assertNotSame('', $check['message'], $check['code'] . ': message must not be empty');
        }
    }

    public function testCronAliveIsOkWithARecentScheduleRowAndFailsWithNone(): void
    {
        $degraded = $this->checkFor(HealthCheck::CODE_CRON_ALIVE);
        $this->assertSame(HealthCheck::STATUS_FAIL, $degraded['status'], 'No cron_schedule rows at all: cron_alive must fail');

        $this->insertCronSchedule('any_job_code', '-1 minutes');
        $healthy = $this->checkFor(HealthCheck::CODE_CRON_ALIVE);
        $this->assertSame(HealthCheck::STATUS_OK, $healthy['status']);
    }

    public function testSweeperScheduledIsOkWithARecentSweeperRowAndWarnsWithNone(): void
    {
        // A recent row for an UNRELATED job code must not satisfy the
        // sweeper-specific check (it filters on job_code).
        $this->insertCronSchedule('some_other_job', '-1 minutes');
        $degraded = $this->checkFor(HealthCheck::CODE_SWEEPER_SCHEDULED);
        $this->assertSame(HealthCheck::STATUS_WARN, $degraded['status']);

        $this->insertCronSchedule('mageos_workflows_resume_sweeper', '-5 minutes');
        $healthy = $this->checkFor(HealthCheck::CODE_SWEEPER_SCHEDULED);
        $this->assertSame(HealthCheck::STATUS_OK, $healthy['status']);
    }

    public function testStuckExecutionsIsOkWithNoneAndFailsWithAStalePendingRow(): void
    {
        $healthy = $this->checkFor(HealthCheck::CODE_STUCK_EXECUTIONS);
        $this->assertSame(HealthCheck::STATUS_OK, $healthy['status']);

        $workflowId = $this->saveEnabledWorkflow('health check stuck execution fixture');
        $executionId = $this->insertExecution($workflowId, WorkflowExecutionInterface::STATUS_PENDING);
        $this->rewindTriggeredAt($executionId, '-20 minutes');

        $degraded = $this->checkFor(HealthCheck::CODE_STUCK_EXECUTIONS);
        $this->assertSame(HealthCheck::STATUS_FAIL, $degraded['status']);
        $this->assertStringContainsString('1 execution(s) pending', $degraded['message']);
    }

    public function testStuckExecutionsIgnoresARecentPendingRow(): void
    {
        $workflowId = $this->saveEnabledWorkflow('health check recent pending fixture');
        // Pending but within the stale window (default triggered_at = now).
        $this->insertExecution($workflowId, WorkflowExecutionInterface::STATUS_PENDING);

        $result = $this->checkFor(HealthCheck::CODE_STUCK_EXECUTIONS);
        $this->assertSame(HealthCheck::STATUS_OK, $result['status'], 'A fresh pending execution is not "stuck" yet');
    }

    public function testOverdueResumesIsOkWithNoneAndFailsWithAStaleWaitingStep(): void
    {
        $healthy = $this->checkFor(HealthCheck::CODE_OVERDUE_RESUMES);
        $this->assertSame(HealthCheck::STATUS_OK, $healthy['status']);

        $workflowId = $this->saveEnabledWorkflow('health check overdue resume fixture');
        $executionId = $this->insertExecution($workflowId, WorkflowExecutionInterface::STATUS_WAITING);
        $stepId = $this->insertWaitingStep($executionId, '-15 minutes');
        $this->assertGreaterThan(0, $stepId);

        $degraded = $this->checkFor(HealthCheck::CODE_OVERDUE_RESUMES);
        $this->assertSame(HealthCheck::STATUS_FAIL, $degraded['status']);
        $this->assertStringContainsString('overdue for resume', $degraded['message']);
    }

    public function testEventsThatNobodyReadsFailWithoutRabbitMq(): void
    {
        $config = $this->createStub(DeploymentConfig::class);
        $objectManager = Bootstrap::getObjectManager();
        $this->healthCheck = $objectManager->create(HealthCheck::class, [
            'eventQueue' => $objectManager->create(EventQueue::class, [
                'deploymentConfig' => $config,
                'consumerConfig' => $this->consumerConfig('db'),
                'publisherConfig' => $this->publisherConfig('db'),
            ]),
        ]);

        $this->insertEvent('-5 minutes');
        $this->assertSame(HealthCheck::STATUS_WARN, $this->checkFor(HealthCheck::CODE_QUEUE_BACKEND)['status']);

        $this->insertEvent('-20 minutes');
        $unread = $this->checkFor(HealthCheck::CODE_QUEUE_BACKEND);
        $this->assertSame(HealthCheck::STATUS_FAIL, $unread['status']);
        $this->assertStringContainsString('1 event(s) waiting', $unread['message']);
    }

    public function testEventsThatNobodyReadsInRabbitMqFailAfterAWhile(): void
    {
        foreach ([10 => HealthCheck::STATUS_OK, 18 => HealthCheck::STATUS_FAIL] as $minutes => $status) {
            $queue = $this->useRabbitMq();
            // 12 events, then one more every four minutes
            for ($count = 12; $minutes >= 0; $minutes -= 4, $count++) {
                $queue->clock = time() - $minutes * 60;
                $queue->answer = [$count, 0];
                $queue->watch();
            }
            $check = $this->checkFor(HealthCheck::CODE_QUEUE_BACKEND);
            $this->assertSame($status, $check['status']);
        }
        $this->assertSame('16', $check['detail']);

        // Cron started a consumer for a moment
        $queue->clock = time();
        $queue->answer = [3, 0];
        $queue->watch();
        $this->assertSame(HealthCheck::STATUS_OK, $this->checkFor(HealthCheck::CODE_QUEUE_BACKEND)['status']);
    }

    public function testABusyConsumerIsNoProblem(): void
    {
        $queue = $this->useRabbitMq();
        foreach ([20, 16, 12, 8, 4, 0] as $index => $minutes) {
            $queue->clock = time() - $minutes * 60;
            $queue->answer = [100 + $index, 1];
            $queue->watch();
        }
        $this->assertSame(HealthCheck::STATUS_OK, $this->checkFor(HealthCheck::CODE_QUEUE_BACKEND)['status']);
    }

    public function testAHostThatDoesNotAnswerFailsAtOnce(): void
    {
        $this->useRabbitMq()->answer = null;

        $this->assertSame(HealthCheck::STATUS_FAIL, $this->checkFor(HealthCheck::CODE_QUEUE_UNREACHABLE)['status']);
    }

    public function testAnEmptyRabbitMqQueueCannotHideEventsSentToTheDatabase(): void
    {
        $this->useRabbitMq('db', 'amqp');
        $check = $this->checkFor(HealthCheck::CODE_QUEUE_MISMATCH);

        $this->assertSame(HealthCheck::STATUS_FAIL, $check['status']);
        $this->assertStringContainsString('event.trigger.consumer', $check['message']);
        $this->assertStringContainsString('cache', $check['message']);
    }

    public function testAConsumerReadingTheDatabaseCannotReceiveRabbitMqEvents(): void
    {
        $this->useRabbitMq('amqp', 'db');
        $this->assertSame(HealthCheck::STATUS_FAIL, $this->checkFor(HealthCheck::CODE_QUEUE_MISMATCH)['status']);
    }

    public function testARequiredButMissingHostStillHasItsOwnRemedy(): void
    {
        $this->useRabbitMq('db', 'amqp', false);
        $check = $this->checkFor(HealthCheck::CODE_QUEUE_BACKEND);

        $this->assertSame(HealthCheck::STATUS_FAIL, $check['status']);
        $this->assertStringContainsString('Configure RabbitMQ', $check['message']);
    }

    private function consumerConfig(string $name): ConsumerConfigInterface
    {
        $consumer = $this->createStub(ConsumerConfigItemInterface::class);
        $consumer->method('getConnection')->willReturn($name);
        $consumers = $this->createStub(ConsumerConfigInterface::class);
        $consumers->method('getConsumer')->willReturnMap([['event.trigger.consumer', $consumer]]);
        return $consumers;
    }

    private function publisherConfig(string $name): PublisherConfigInterface
    {
        $connection = $this->createStub(PublisherConnectionInterface::class);
        $connection->method('getName')->willReturn($name);
        $publisher = $this->createStub(PublisherConfigItemInterface::class);
        $publisher->method('getConnection')->willReturn($connection);
        $publishers = $this->createStub(PublisherConfigInterface::class);
        $publishers->method('getPublisher')->willReturnMap([['event.trigger', $publisher]]);
        return $publishers;
    }

    /**
     * @return EventQueue&object{clock: int, answer: array{int, int}|null}
     */
    private function useRabbitMq(
        string $publisher = 'amqp',
        string $consumer = 'amqp',
        bool $hasHost = true
    ): EventQueue
    {
        $objectManager = Bootstrap::getObjectManager();
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn($hasHost ? 'rabbitmq' : null);
        $queue = new class (
            $config,
            $this->consumerConfig($consumer),
            $objectManager->get(ObjectManagerInterface::class),
            new ArrayCache(),
            new NullLogger(),
            $this->publisherConfig($publisher)
        ) extends EventQueue {
            public ?int $clock = null;

            /** @var array{int, int}|null */
            public ?array $answer = [0, 0];

            protected function now(): int
            {
                return $this->clock ?? time();
            }

            protected function ask(): array
            {
                return $this->answer ?? throw new \RuntimeException('Connection refused');
            }
        };
        $this->healthCheck = $objectManager->create(HealthCheck::class, ['eventQueue' => $queue]);

        return $queue;
    }

    private function insertEvent(string $age): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->insertOnDuplicate($this->resourceConnection->getTableName('queue'), ['name' => 'event.trigger']);
        $connection->insert(
            $this->resourceConnection->getTableName('queue_message'),
            ['topic_name' => 'event.trigger', 'body' => '{}']
        );
        $messageId = $connection->lastInsertId();
        $connection->insert($this->resourceConnection->getTableName('queue_message_status'), [
            'queue_id' => $connection->fetchOne(
                $connection->select()
                    ->from($this->resourceConnection->getTableName('queue'), 'id')
                    ->where('name = ?', 'event.trigger')
            ),
            'message_id' => $messageId,
            'status' => 2,
            'updated_at' => gmdate('Y-m-d H:i:s', strtotime($age)),
        ]);
    }

    public function testACheckThatFailsItselfLeavesTheOthersAlone(): void
    {
        $lostRuns = $this->createStub(LostRuns::class);
        $lostRuns->method('countOld')->willThrowException(new \RuntimeException('Table not found'));
        $healthCheck = Bootstrap::getObjectManager()->create(HealthCheck::class, ['lostRuns' => $lostRuns]);

        $statuses = array_column($healthCheck->runChecks(), 'status', 'code');

        $this->assertCount(9, $statuses);
        $this->assertSame(HealthCheck::STATUS_WARN, $statuses[HealthCheck::CODE_LOST_RUNS]);
        $this->assertSame(HealthCheck::STATUS_OK, $statuses[HealthCheck::CODE_OVERDUE_RESUMES]);
    }

    /**
     * @return array{code: string, status: string, message: string}
     */
    private function checkFor(string $code): array
    {
        foreach ($this->healthCheck->runChecks() as $check) {
            if ($check['code'] === $code) {
                return $check;
            }
        }
        $this->fail("No check found for code \"$code\"");
    }

    private function saveEnabledWorkflow(string $name): int
    {
        $workflow = $this->workflowFactory->create();
        $workflow->setName($name);
        $workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
        $workflow->setTriggerType(WorkflowInterface::TRIGGER_TYPE_EVENT);
        $workflow->setTriggerRef('sales.order.created');
        $workflow->setEntityType('sales_order');
        $workflow->setDefinition(json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'x'], 'next' => null],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return (int) $this->workflowRepository->save($workflow)->getWorkflowId();
    }

    private function insertExecution(int $workflowId, string $status): int
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mageos_workflow_execution');
        $connection->insert($table, [
            'uuid' => $this->randomUuid(),
            'workflow_id' => $workflowId,
            'workflow_version' => 1,
            'definition_snapshot' => '{"schema":1,"entry":"s1","steps":{"s1":{"type":"action","action":"order.add_comment","config":{},"next":null}}}',
            'entity_id' => 1,
            'store_id' => 1,
            'status' => $status,
            'waiting_event' => $status === WorkflowExecutionInterface::STATUS_WAITING ? 'sales.order.updated' : null,
        ]);
        return (int) $connection->lastInsertId($table);
    }

    private function insertWaitingStep(int $executionId, string $resumeAtRelative): int
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mageos_workflow_execution_step');
        $connection->insert($table, [
            'execution_id' => $executionId,
            'step_key' => 's1',
            'status' => WorkflowExecutionStepInterface::STATUS_WAITING,
            'resume_at' => (new \DateTime($resumeAtRelative, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
        return (int) $connection->lastInsertId($table);
    }

    private function rewindTriggeredAt(int $executionId, string $relative): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mageos_workflow_execution');
        $connection->update(
            $table,
            ['triggered_at' => (new \DateTime($relative, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s')],
            ['execution_id = ?' => $executionId]
        );
    }

    private function clearCronSchedule(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('cron_schedule');
        $connection->delete($table);
    }

    private function insertCronSchedule(string $jobCode, string $scheduledAtRelative): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('cron_schedule');
        $connection->insert($table, [
            'job_code' => $jobCode,
            'status' => 'success',
            'created_at' => (new \DateTime('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
            'scheduled_at' => (new \DateTime($scheduledAtRelative, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ]);
    }

    private function randomUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
