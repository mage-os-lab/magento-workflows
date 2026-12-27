<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Engine;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Notification\NotifierInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Engine\CircuitBreaker;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubLockManager;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\Workflows\Test\Unit\Stub\WorkflowStub;
use Psr\Log\NullLogger;
use PHPUnit\Framework\TestCase;

/**
 * N failed runs in a row pause the workflow (status = suspended) and tell the
 * shop; a run that works starts the count again; and the breaker itself must
 * never crash the consumer.
 */
class CircuitBreakerTest extends TestCase
{
    private const WORKFLOW_ID = 42;

    private BreakerFakeCache $cache;

    private BreakerRecordingNotifier $notifier;

    private BreakerFakeWorkflowRepository $repository;

    private WorkflowStub $workflow;

    private StubLockManager $locks;

    /** @var EventManagerInterface&object{events: array<int, array{0: string, 1: array<string, mixed>}>} */
    private EventManagerInterface $events;

    public function setUp(): void
    {
        $this->cache = new BreakerFakeCache();
        $this->notifier = new BreakerRecordingNotifier();
        $this->locks = new StubLockManager();
        $this->workflow = (new WorkflowStub(self::WORKFLOW_ID))
            ->setStatus(WorkflowInterface::STATUS_ENABLED)
            ->setName('Refund follow-up');
        $this->repository = new BreakerFakeWorkflowRepository($this->workflow);
        $this->events = new class implements EventManagerInterface {
            public array $events = [];

            public function dispatch($eventName, array $data = [])
            {
                $this->events[] = [$eventName, $data];
            }
        };
    }

    private function breaker(int $threshold = 3): CircuitBreaker
    {
        $config = $threshold > 0
            ? new StubScopeConfig([CircuitBreaker::CONFIG_THRESHOLD => $threshold])
            : new StubScopeConfig();

        return new CircuitBreaker(
            $this->cache,
            $config,
            $this->repository,
            $this->notifier,
            new NullLogger(),
            $this->events,
            new StubBackendUrl(),
            $this->locks
        );
    }

    private function failRun(CircuitBreaker $breaker): void
    {
        $execution = new WorkflowExecutionStub('uuid', 9, 1);
        $execution->setExecutionId(50)->setWorkflowId(self::WORKFLOW_ID);
        $breaker->recordFailure($execution, 'The server was not found.', 'call');
    }

    public function testFailuresBelowTheThresholdDoNotSuspend(): void
    {
        $breaker = $this->breaker(3);

        $this->failRun($breaker);
        $this->failRun($breaker);

        $this->assertSame(WorkflowInterface::STATUS_ENABLED, $this->workflow->getStatus());
        $this->assertCount(0, $this->notifier->critical);
        $this->assertSame(2, $breaker->getFailureCount(self::WORKFLOW_ID));
    }

    public function testCountsRunsThatAreWeeksApart(): void
    {
        $this->failRun($this->breaker(3));

        $this->assertTrue($this->cache->lifetime > 31 * 86400);
    }

    public function testThresholdConsecutiveFailuresSuspendTheWorkflow(): void
    {
        $breaker = $this->breaker(3);

        $this->failRun($breaker);
        $this->failRun($breaker);
        $this->failRun($breaker);

        $this->assertSame(WorkflowInterface::STATUS_SUSPENDED, $this->workflow->getStatus());
        $this->assertCount(1, $this->repository->saved);
    }

    public function testTellsTheShopWhatHappenedAndWhere(): void
    {
        $breaker = $this->breaker(3);

        for ($i = 0; $i < 4; $i++) {
            $this->failRun($breaker);
        }

        $this->assertSame([[
            'title' => 'The workflow "Refund follow-up" was turned off after errors',
            'description' => 'It failed 3 times in a row. It doesn\'t start any more. '
                . 'Look at its runs to see why, fix the cause, then turn it on again.',
            'url' => 'https://shop.test/admin/mageos_workflows/execution/index?filters[workflow_id]=42',
        ]], $this->notifier->critical);
        [[$name, $data]] = $this->events->events;
        $this->assertSame(CircuitBreaker::EVENT_SUSPENDED, $name);
        $this->assertSame(50, $data['execution']->getExecutionId());
        unset($data['execution']);
        $this->assertSame(
            ['step_key' => 'call', 'error' => 'The server was not found.', 'failed_runs' => 3],
            $data
        );
    }

    public function testTripResetsTheFailureCounter(): void
    {
        // A re-enabled workflow starts with a clean slate, not one failure
        // away from instant re-suspension.
        $breaker = $this->breaker(3);

        for ($i = 0; $i < 3; $i++) {
            $this->failRun($breaker);
        }

        $this->assertSame(0, $breaker->getFailureCount(self::WORKFLOW_ID));
    }

    public function testSuccessBeforeTheThresholdResetsTheCounter(): void
    {
        // "Consecutive" means consecutive: 2 failures + success + 2 failures
        // never reaches a threshold of 3.
        $breaker = $this->breaker(3);

        $this->failRun($breaker);
        $this->failRun($breaker);
        $breaker->recordSuccess(self::WORKFLOW_ID);

        $this->assertSame(0, $breaker->getFailureCount(self::WORKFLOW_ID));

        $this->failRun($breaker);
        $this->failRun($breaker);

        $this->assertSame(WorkflowInterface::STATUS_ENABLED, $this->workflow->getStatus());
        $this->assertCount(0, $this->notifier->critical);
        $this->assertSame(2, $breaker->getFailureCount(self::WORKFLOW_ID));
    }

    public function testDefaultThresholdIsTenWhenUnconfigured(): void
    {
        $breaker = $this->breaker(0); // empty scope config => default applies

        for ($i = 0; $i < 9; $i++) {
            $this->failRun($breaker);
        }
        $this->assertSame(WorkflowInterface::STATUS_ENABLED, $this->workflow->getStatus());

        $this->failRun($breaker);
        $this->assertSame(WorkflowInterface::STATUS_SUSPENDED, $this->workflow->getStatus());
    }

    public function testAPauseThatCanNotBeStoredIsTriedAgainWithTheNextFailure(): void
    {
        $breaker = $this->breaker(3);
        foreach (['throwOnSave', 'throwOnGetById'] as $problem) {
            $this->repository->$problem = true;
            for ($i = 0; $i < 3; $i++) {
                $this->failRun($breaker);
            }
            $this->repository->$problem = false;
            // It is still on, so nobody is told otherwise
            $this->assertCount(0, $this->notifier->critical);
            $this->workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
        }

        $this->failRun($breaker);
        $this->assertSame(WorkflowInterface::STATUS_SUSPENDED, $this->workflow->getStatus());
        $this->assertCount(1, $this->notifier->critical);
    }

    public function testLeavesTheWorkflowToARunThatIsAlreadyPausingIt(): void
    {
        $this->locks->lock('mageos_workflow_pause_' . self::WORKFLOW_ID);

        $this->failRun($this->breaker(1));

        $this->assertCount(0, $this->repository->saved);
        $this->assertCount(0, $this->notifier->critical);
        $this->assertCount(1, $this->locks->locked, 'It is still locked for the other run');
    }

    public function testFailingNotifierDoesNotCrashTheCaller(): void
    {
        $this->notifier->throwOnCritical = true;
        $breaker = $this->breaker(3);

        for ($i = 0; $i < 3; $i++) {
            $this->failRun($breaker);
        }

        // The suspension itself still landed.
        $this->assertSame(WorkflowInterface::STATUS_SUSPENDED, $this->workflow->getStatus());
    }

    public function testRunsThatFailAfterTheWorkflowWasTurnedOffChangeNothing(): void
    {
        foreach ([WorkflowInterface::STATUS_SUSPENDED, WorkflowInterface::STATUS_DISABLED] as $status) {
            $this->workflow->setStatus($status);
            $breaker = $this->breaker(3);

            for ($i = 0; $i < 3; $i++) {
                $this->failRun($breaker);
            }

            $this->assertCount(0, $this->repository->saved);
            $this->assertCount(0, $this->notifier->critical);
            $this->assertSame($status, $this->workflow->getStatus());
        }
    }
}

/**
 * In-memory CacheInterface: identifier => string, false on miss (untyped
 * signatures matching the real Magento interface, like the admin-extension
 * FakeCache stub).
 */
class BreakerFakeCache implements CacheInterface
{
    /** @var array<string, string> */
    public array $data = [];

    public ?int $lifetime = null;

    public function getFrontend()
    {
        throw new \BadMethodCallException(__METHOD__);
    }

    public function load($identifier)
    {
        return $this->data[$identifier] ?? false;
    }

    public function save($data, $identifier, $tags = [], $lifeTime = null)
    {
        $this->data[$identifier] = $data;
        $this->lifetime = $lifeTime;
        return true;
    }

    public function remove($identifier)
    {
        unset($this->data[$identifier]);
        return true;
    }

    public function clean($tags = [])
    {
        return true;
    }
}

/**
 * Records addCritical calls; optionally throws to simulate a broken inbox.
 */
class BreakerRecordingNotifier implements NotifierInterface
{
    /** @var array<int, array{title: string, description: string, url: string}> */
    public array $critical = [];

    public bool $throwOnCritical = false;

    public function add($severity, $title, $description, $url = '', $isInternal = true)
    {
        return $this;
    }

    public function addCritical($title, $description, $url = '', $isInternal = true)
    {
        if ($this->throwOnCritical) {
            throw new \RuntimeException('inbox table gone');
        }
        $this->critical[] = ['title' => $title, 'description' => $description, 'url' => $url];
        return $this;
    }

    public function addMajor($title, $description, $url = '', $isInternal = true)
    {
        return $this;
    }

    public function addMinor($title, $description, $url = '', $isInternal = true)
    {
        return $this;
    }

    public function addNotice($title, $description, $url = '', $isInternal = true)
    {
        return $this;
    }

    public function remove($notificationId)
    {
        return $this;
    }

    public function markAsRead($notificationId)
    {
        return $this;
    }
}

/**
 * Single-workflow repository fake with switchable failure modes for the
 * suspend write path.
 */
class BreakerFakeWorkflowRepository implements WorkflowRepositoryInterface
{
    /** @var WorkflowInterface[] */
    public array $saved = [];

    public bool $throwOnSave = false;

    public bool $throwOnGetById = false;

    public function __construct(private readonly WorkflowInterface $workflow)
    {
    }

    public function save(WorkflowInterface $workflow): WorkflowInterface
    {
        if ($this->throwOnSave) {
            throw new \RuntimeException('deadlock while suspending');
        }
        $this->saved[] = $workflow;
        return $workflow;
    }

    public function getById(int $workflowId): WorkflowInterface
    {
        if ($this->throwOnGetById) {
            throw new \RuntimeException('workflow table unavailable');
        }
        return $this->workflow;
    }

    public function getList(
        \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
    ): \Magento\Framework\Api\SearchResultsInterface {
        throw new \RuntimeException('not used');
    }

    public function delete(WorkflowInterface $workflow): bool
    {
        return true;
    }

    public function deleteById(int $workflowId): bool
    {
        return true;
    }
}
