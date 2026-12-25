<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Queue;

use Magento\Framework\DataObject;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\RunLock;
use MageOS\Workflows\Model\Rule\HydrationProvider;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;
use MageOS\Workflows\Test\Unit\Stub\RecordingRetryLater;
use MageOS\Workflows\Test\Unit\Stub\StubLockManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class EntityCacheCleanerTest extends TestCase
{
    public function testEveryRunSeesTheEntityAsItIsNow(): void
    {
        $order = new class implements EntityHydratorInterface {
            public string $status = 'pending';

            public function hydrate(int $entityId): ?DataObject
            {
                return new DataObject(['status' => $this->status]);
            }
        };
        $provider = new HydrationProvider(['sales_order' => $order]);
        $executor = new class ($provider) extends Executor {
            /** @var string[] */
            public array $seen = [];

            public function __construct(private readonly HydrationProvider $provider)
            {
            }

            public function execute(int $executionId): void
            {
                $this->seen[] = (string) $this->provider->getEntity('sales_order', 9)?->getData('status');
            }
        };
        $cleaner = new EntityCacheCleaner([$provider]);
        $consumer = new ExecuteConsumer($executor, new NullLogger(), $cleaner, new RecordingRetryLater(), new RunLock(new StubLockManager(), new NullLogger()));

        $consumer->process('1');
        $order->status = 'complete';
        $consumer->process('2');

        $this->assertSame(['pending', 'complete'], $executor->seen);
    }

    public function testEntitiesThatPointAtEachOtherAreFreedAfterAFewRuns(): void
    {
        $cleaner = new EntityCacheCleaner();
        $order = new \stdClass();
        $order->item = new \stdClass();
        $order->item->order = $order;
        $left = \WeakReference::create($order);
        unset($order);

        for ($run = 0; $run < 10; $run++) {
            $cleaner->clean();
        }

        $this->assertNull($left->get());
    }

    public function testEmptiesWhatHasNoResetHookBeforeMagento247(): void
    {
        $registry = new DataObject(['9' => 'pending']);

        (new EntityCacheCleaner([$registry]))->clean();

        $this->assertSame([], $registry->getData());
    }
}
