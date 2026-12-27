<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Unit;

use Magento\Framework\Model\CallbackPool;
use MageOS\AsyncEvents\Api\AsyncEventPublisherInterface;
use MageOS\AsyncEvents\Model\AsyncEventTriggerHandler;
use MageOS\AsyncEvents\Service\AsyncEvent\EventDispatcher;
use MageOS\CommonAsyncEvents\Service\PublishingService;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\Workflows\Test\Unit\Stub\StubPauseSwitch;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\WorkflowsTriggersCore\Plugin\PublishAfterCommitPlugin;
use MageOS\WorkflowsTriggersCore\Plugin\QueuedEventPlugin;
use MageOS\WorkflowsTriggersCore\Service\AfterCommit;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingLogger;
use PHPUnit\Framework\TestCase;

/**
 * The way of an event from the observer through the queue to the notifiers.
 */
class EventDeliveryTest extends TestCase
{
    private const EVENT = 'sales.order.status_changed';

    private FakeConnection $connection;

    private WorkflowChain $chain;

    /** @var object records [event, message] */
    private object $queue;

    /** @var object records [event, data, chain] */
    private object $dispatcher;

    /** How often loaded records were forgotten */
    public int $cleaned = 0;

    public function setUp(): void
    {
        $this->connection = new FakeConnection([self::EVENT, 'catalog.product.price_changed'], [self::EVENT]);
        $this->chain = new WorkflowChain();
        $this->queue = new class implements AsyncEventPublisherInterface {
            public array $messages = [];

            public function publish(string $eventName, array $data, int $storeId): void
            {
                $this->messages[] = [$eventName, $data];
            }
        };
        $this->dispatcher = new class ($this->chain) extends EventDispatcher {
            public array $delivered = [];
            public array $suppressed = [];
            public ?\Exception $exception = null;

            public function __construct(private readonly WorkflowChain $chain)
            {
            }

            public function dispatch(string $eventName, mixed $output, int $storeId = 0): void
            {
                if ($this->exception !== null) {
                    throw $this->exception;
                }
                $this->delivered[] = [$eventName, $output, $this->chain->get()];
                $this->suppressed[] = (new WorkflowSuppression(new StubPauseSwitch()))->isSuppressed();
            }
        };
    }

    private function publisher(?RecordingLogger $logger = null): EventPublisher
    {
        $resource = new FakeResourceConnection($this->connection);
        return new EventPublisher(
            $this->queue,
            $resource,
            new AfterCommit($resource),
            $this->chain,
            $logger ?? new RecordingLogger(),
            new WorkflowSuppression(new StubPauseSwitch()),
            new TriggerSettings(new StubTriggerRegistry(), new StubScopeConfig())
        );
    }

    private function consume(array $message, ?callable $onProceed = null): array
    {
        $proceeded = [];
        $cache = new class ($this) {
            public function __construct(private readonly EventDeliveryTest $test)
            {
            }

            public function _resetState(): void
            {
                $this->test->cleaned++;
            }
        };
        $plugin = new QueuedEventPlugin(
            $this->dispatcher,
            $this->chain,
            new EntityCacheCleaner([$cache]),
            new RecordingLogger()
        );
        $plugin->aroundProcess(
            new class extends AsyncEventTriggerHandler {
                public function __construct()
                {
                }
            },
            function (array $queueMessage) use (&$proceeded, $onProceed): void {
                $proceeded[] = [$queueMessage, $this->chain->get()];
                $onProceed && $onProceed();
            },
            [$message[0], json_encode($message[1]), '0']
        );
        return $proceeded;
    }

    private function commit(): void
    {
        $this->connection->transactionLevel = 0;
        foreach (CallbackPool::get(spl_object_hash($this->connection)) as $callback) {
            $callback();
        }
    }

    public function testEventNobodyListensToIsNotPublished(): void
    {
        $this->publisher()->publish('customer.group_changed', ['entity_id' => 1]);

        $this->assertSame([], $this->queue->messages);
        $this->assertFalse($this->publisher()->isUsed('customer.group_changed'));
        $this->assertTrue($this->publisher()->isUsed(self::EVENT));
    }

    public function testDataIsOnlyPreparedForUsedEventsAndNeverBreaksTheSave(): void
    {
        $prepared = 0;
        $getData = static function () use (&$prepared): array {
            $prepared++;
            return ['entity_id' => 1];
        };
        $logger = new RecordingLogger();
        $publisher = $this->publisher($logger);

        $publisher->publishSafely('customer.group_changed', $getData);
        $this->assertSame(0, $prepared);

        $publisher->publishSafely(self::EVENT, $getData);
        $publisher->publishSafely(self::EVENT, static fn () => null);
        $this->assertCount(1, $this->queue->messages);

        $publisher->publishSafely(self::EVENT, static fn () => throw new \RuntimeException('Broken'));
        $this->assertStringContainsString('Broken', $logger->allMessages());
    }

    public function testEventIsPublishedOnceTheChangeIsCommitted(): void
    {
        $this->connection->transactionLevel = 1;
        $this->publisher()->publish(self::EVENT, ['entity_id' => 1]);
        $this->assertCount(0, $this->queue->messages);

        $this->commit();
        $this->assertCount(1, $this->queue->messages);
    }

    public function testSavingTheSameChangeTwiceIsOneEvent(): void
    {
        $publisher = $this->publisher();
        foreach (['holded', 'holded', 'pending', 'pending'] as $status) {
            $publisher->publish(self::EVENT, ['entity_id' => 1, 'to_status' => $status]);
        }
        $this->assertCount(2, $this->queue->messages);

        // The same change again, after it was undone or in a new request: that's a real one
        $publisher->publish(self::EVENT, ['entity_id' => 1, 'to_status' => 'holded']);
        $this->publisher()->publish(self::EVENT, ['entity_id' => 1, 'to_status' => 'holded']);
        $ids = array_map(
            static fn (array $message): string => $message[1][EventPublisher::KEY_DATA]['event_id'],
            $this->queue->messages
        );
        $this->assertCount(4, array_unique($ids));
    }

    public function testManyRecordsAtOnceAndEventsThatLoadTheRecord(): void
    {
        $publisher = $this->publisher();
        $publisher->publishAll(self::EVENT, [['entity_id' => 1], ['entity_id' => 1], ['entity_id' => 2]]);
        $this->assertSame([1, 2], array_map(
            static fn (array $message): int => $message[1][EventPublisher::KEY_DATA]['entity_id'],
            $this->queue->messages
        ));

        $this->queue->messages = [];
        $this->chain->follow([7], static fn () => $publisher->publishUpstream(self::EVENT, [['productId' => 5]]));
        $this->assertSame(
            [[self::EVENT, ['productId' => 5, EventPublisher::KEY_CHAIN => [7]]]],
            $this->queue->messages
        );
        // Async Events loads the record itself
        $this->assertCount(1, $this->consume($this->queue->messages[0]));
    }

    public function testRolledBackChangeIsNotPublished(): void
    {
        $this->connection->transactionLevel = 1;
        $this->publisher()->publish(self::EVENT, ['entity_id' => 1]);
        CallbackPool::clear(spl_object_hash($this->connection));

        $this->commit();
        $this->assertSame([], $this->queue->messages);
    }

    public function testDataAndWorkflowChainArriveAsPublished(): void
    {
        $data = ['entity_id' => 1, 'from_status' => 'pending', 'to_status' => 'processing'];
        $this->chain->follow([7], fn () => $this->publisher()->publish(self::EVENT, $data));

        $proceeded = $this->consume($this->queue->messages[0]);

        $this->assertCount(1, $this->dispatcher->delivered);
        [$event, $delivered, $chain] = $this->dispatcher->delivered[0];
        $this->assertSame(self::EVENT, $event);
        $this->assertSame($data, array_diff_key($delivered, ['event_id' => true]));
        $this->assertSame([7], $chain);
        $this->assertSame([], $proceeded);
        $this->assertSame([], $this->chain->get());
        $this->assertSame(1, $this->cleaned);
    }

    public function testFailedDeliveryDoesNotStopTheConsumer(): void
    {
        $this->publisher()->publish(self::EVENT, ['entity_id' => 1]);
        $this->dispatcher->exception = new \RuntimeException('Broken');

        $this->consume($this->queue->messages[0]);

        $this->assertSame([], $this->dispatcher->delivered);
    }

    public function testAnImportThatKeepsWorkflowsSilentDoesSoBehindTheQueueToo(): void
    {
        WorkflowSuppression::scope(function (): void {
            $this->publisher()->publish(self::EVENT, ['entity_id' => 1]);
            $this->publisher()->publish('catalog.product.price_changed', ['entity_id' => 1]);
        });
        $this->publisher()->publish(self::EVENT, ['entity_id' => 2]);

        // Only a digest gets what an import changes, nothing is queued for the other event
        $this->assertSame([self::EVENT, self::EVENT], array_column($this->queue->messages, 0));
        array_map($this->consume(...), $this->queue->messages);
        $this->assertSame([true, false], $this->dispatcher->suppressed);
    }

    public function testUpstreamEventsOfAnImportAreSilentToo(): void
    {
        $published = [];
        $plugin = new PublishAfterCommitPlugin(
            new AfterCommit(new FakeResourceConnection($this->connection)),
            $this->chain,
            new WorkflowSuppression(new StubPauseSwitch())
        );
        $service = (new \ReflectionClass(PublishingService::class))->newInstanceWithoutConstructor();
        $publish = static function (string $eventName, array $arguments) use (&$published): void {
            $published[] = [$eventName, $arguments];
        };
        WorkflowSuppression::scope(
            static fn () => $plugin->aroundPublish($service, $publish, 'catalog.product.updated', ['productId' => 5])
        );

        $silent = null;
        $this->consume($published[0], static function () use (&$silent): void {
            $silent = (new WorkflowSuppression(new StubPauseSwitch()))->isSuppressed();
        });
        $this->assertTrue($silent);
    }

    public function testUpstreamEventWaitsForTheCommitAndKeepsTheChain(): void
    {
        $published = [];
        $plugin = new PublishAfterCommitPlugin(
            new AfterCommit(new FakeResourceConnection($this->connection)),
            $this->chain,
            new WorkflowSuppression(new StubPauseSwitch())
        );
        $service = new class extends PublishingService {
            public function __construct()
            {
            }
        };
        $publish = static function (string $eventName, array $arguments) use (&$published): void {
            $published[] = [$eventName, $arguments];
        };

        $this->connection->transactionLevel = 1;
        $this->chain->follow(
            [7, 9],
            static fn () => $plugin->aroundPublish($service, $publish, 'sales.order.updated', ['id' => 5])
        );
        $this->assertSame([], $published);
        $this->commit();
        $this->assertSame(5, $published[0][1]['id']);

        $proceeded = $this->consume($published[0]);
        $this->assertCount(1, $proceeded);
        $this->assertSame([7, 9], $proceeded[0][1]);
        $this->assertSame([], $this->dispatcher->delivered);
    }
}
