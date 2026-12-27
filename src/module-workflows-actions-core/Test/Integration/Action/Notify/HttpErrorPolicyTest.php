<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Notify;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Cron\ResumeSweeper;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsActionsCore\Action\Notify\Webhook;
use PHPUnit\Framework\TestCase;

/**
 * Exercise real steps and retry scheduling. Only the HTTP service and the queue transport are in memory.
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class HttpErrorPolicyTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private MockHandler $service;
    private Executor $executor;

    public function testTheNextStepCanBranchOnTheStatusOfAnOptionalRequest(): void
    {
        $id = $this->start('continue', 'fail', 404);
        self::assertSame('complete', $this->reloadExecution($id)->getStatus());
        self::assertSame(['send' => 'complete', 'note' => 'complete'], $this->stepStatuses($id));
        $context = json_decode((string) $this->reloadExecution($id)->getContext(), true);
        self::assertTrue($context['steps']['send']['continued_after_error']);
        self::assertSame('Supplier status 404', $context['steps']['note']['message']);
    }

    public function testAnImmediateFailureDoesNotScheduleAnotherAttemptOrRunTheNextStep(): void
    {
        $id = $this->start('continue', 'fail', 503);
        self::assertSame('failed', $this->reloadExecution($id)->getStatus());
        self::assertSame(['send' => 'failed'], $this->stepStatuses($id));
        self::assertNull($this->stepRows($id)[0]['resume_at']);
    }

    public function testASecondDeliveryAfterARateLimitFinishesOnce(): void
    {
        $id = $this->start('fail', 'retry', 429);
        $this->resumeAfter($id, 5, 200);
        $this->consumer(ResumeConsumer::class)->process((string) $id);
        self::assertSame('complete', $this->reloadExecution($id)->getStatus());
        self::assertSame(['send', 'note'], $this->stepKeys($id));
        $context = json_decode((string) $this->reloadExecution($id)->getContext(), true);
        self::assertSame('Supplier status 200', $context['steps']['note']['message']);
    }

    public function testRetriedClientErrorsRespectTheExistingAttemptLimit(): void
    {
        $id = $this->start('retry', 'continue', 409);
        foreach (RetryLater::WAIT_MINUTES as $minutes) {
            $this->resumeAfter($id, $minutes, 409);
        }
        self::assertSame('failed', $this->reloadExecution($id)->getStatus());
        self::assertSame(['send' => 'failed'], $this->stepStatuses($id));
    }

    public function testAnOutageCanLastLongerThanThreeRetriesAndStillRecover(): void
    {
        $id = $this->start('fail', 'retry', 429, 'day');
        $started = gmdate('Y-m-d H:i:s', time() - 8 * 3600);
        $this->db()->update(
            $this->table('mageos_workflow_execution_step'),
            ['started_at' => $started],
            ['execution_id = ?' => $id]
        );
        foreach ([5, 30, 120] as $minutes) {
            $this->resumeAfter($id, $minutes, 503);
            self::assertSame($started, $this->stepRows($id)[0]['started_at']);
        }
        $this->resumeAfter($id, 120, 200);
        self::assertSame('complete', $this->reloadExecution($id)->getStatus());
        self::assertSame(['send' => 'complete', 'note' => 'complete'], $this->stepStatuses($id));
    }

    public function testAJobThatArrivesAfterTheDeadlineDoesNotSendAnotherRequest(): void
    {
        $id = $this->start('retry', 'fail', 409, 'day');
        $this->db()->update(
            $this->table('mageos_workflow_execution_step'),
            ['started_at' => gmdate('Y-m-d H:i:s', time() - 86401)],
            ['execution_id = ?' => $id]
        );
        $this->resumeAfter($id, 5, 200, false);
        self::assertSame('failed', $this->reloadExecution($id)->getStatus());
        self::assertSame(['send' => 'failed'], $this->stepStatuses($id));
        self::assertStringContainsString('24', $this->stepRows($id)[0]['error']);
    }

    public function testARejectionAfterAnOutageUsesTheRejectionPolicy(): void
    {
        $id = $this->start('continue', 'retry', 503, 'day');
        $this->resumeAfter($id, 5, 404);
        self::assertSame('complete', $this->reloadExecution($id)->getStatus());
        $context = json_decode((string) $this->reloadExecution($id)->getContext(), true);
        self::assertSame('Supplier status 404', $context['steps']['note']['message']);
    }

    private function start(string $client, string $server, int $status, string $window = ''): int
    {
        $this->service = new MockHandler([new Response($status, [], '{}')]);
        $webhook = $this->om()->create(Webhook::class, [
            'httpClient' => new Client(['handler' => $this->service]),
        ]);
        $this->executor = $this->om()->create(Executor::class, [
            'actionPool' => $this->actionPoolWith(['notify.webhook' => $webhook]),
        ]);
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 2,
            'entry' => 'send',
            'steps' => [
                'send' => [
                    'type' => 'action',
                    'action' => 'notify.webhook',
                    'config' => [
                        'url' => 'https://93.184.216.34/stock',
                        'method' => 'OPTIONS',
                        'on_client_error' => $client,
                        'on_server_error' => $server,
                        ...($window !== '' ? ['retry_window' => $window] : []),
                    ],
                    'next' => 'note',
                ],
                'note' => [
                    'type' => 'action',
                    'action' => 'flow.log',
                    'config' => ['message' => 'Supplier status {{ steps.send.status_code }}'],
                    'next' => null,
                ],
            ],
        ]]);
        $id = (int) $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            (int) $this->seededOrder()->getId(),
            1
        )->getExecutionId();
        $this->consumer(ExecuteConsumer::class)->process((string) $id);
        self::assertSame('OPTIONS', $this->service->getLastRequest()?->getMethod());
        self::assertCount(0, $this->service);
        return $id;
    }

    private function resumeAfter(int $id, int $minutes, int $nextStatus, bool $sent = true): void
    {
        self::assertSame('waiting', $this->reloadExecution($id)->getStatus());
        self::assertSame(['send' => 'waiting'], $this->stepStatuses($id));
        $due = strtotime($this->stepRows($id)[0]['resume_at'] . ' UTC');
        self::assertEqualsWithDelta(time() + $minutes * 60, $due, 10);
        $this->db()->update(
            $this->table('mageos_workflow_execution_step'),
            ['resume_at' => gmdate('Y-m-d H:i:s', time() - 1)],
            ['execution_id = ?' => $id]
        );
        $publisher = $this->createMock(PublisherInterface::class);
        $publisher->expects(self::once())->method('publish')->with(ResumeSweeper::TOPIC_RESUME, (string) $id);
        $this->om()->create(ResumeSweeper::class, ['publisher' => $publisher])->execute();
        $this->service->append(new Response($nextStatus, [], '{}'));
        $this->consumer(ResumeConsumer::class)->process((string) $id);
        self::assertCount($sent ? 0 : 1, $this->service);
    }

    /**
     * @param class-string<ExecuteConsumer|ResumeConsumer> $class
     */
    private function consumer(string $class): ExecuteConsumer|ResumeConsumer
    {
        return $this->om()->create($class, [
            'executor' => $this->executor,
            'retryLater' => $this->om()->create(RetryLater::class, ['executor' => $this->executor]),
        ]);
    }
}
