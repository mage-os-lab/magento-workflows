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
use MageOS\Workflows\Model\Rule\HydrationProvider;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;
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
        // Objects without Magento's reset hook (before 2.4.7) are skipped
        $cleaner = new EntityCacheCleaner([$provider, new \stdClass()]);
        $consumer = new ExecuteConsumer($executor, new NullLogger(), $cleaner);

        $consumer->process('1');
        $order->status = 'complete';
        $consumer->process('2');

        $this->assertSame(['pending', 'complete'], $executor->seen);
    }
}
