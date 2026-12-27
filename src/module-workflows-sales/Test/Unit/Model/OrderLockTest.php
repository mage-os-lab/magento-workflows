<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Model;

use Magento\Sales\Model\Order;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Test\Unit\Stub\StubLockManager;
use MageOS\WorkflowsSales\Model\OrderLock;
use PHPUnit\Framework\TestCase;

class OrderLockTest extends TestCase
{
    private StubLockManager $lockManager;
    private Order $order;

    public function setUp(): void
    {
        $this->lockManager = new StubLockManager();
        $this->order = new class ($this->lockManager) extends Order {
            /** @var string[] */
            public array $log = [];

            public function __construct(private readonly StubLockManager $lockManager)
            {
            }

            public function getEntityId(): int
            {
                return 42;
            }

            public function getIncrementId(): string
            {
                return '000000042';
            }

            public function reset()
            {
                $this->log[] = 'reset, ' . ($this->lockManager->locked === [] ? 'free' : 'locked');
                return $this;
            }

            public function load($modelId, $field = null)
            {
                $this->log[] = 'load ' . $modelId;
                return $this;
            }
        };
    }

    public function testReadsTheOrderAgainWhileNoOtherRunChangesIt(): void
    {
        $result = (new OrderLock($this->lockManager))->with($this->order, function (): ActionResult {
            $this->order->log[] = 'work, ' . ($this->lockManager->locked === [] ? 'free' : 'locked');
            return ActionResult::success();
        });

        $this->assertTrue($result->isSuccess());
        $this->assertSame(['reset, locked', 'load 42', 'work, locked'], $this->order->log);
        $this->assertSame([], $this->lockManager->locked);
    }

    public function testAnErrorEndsTheLock(): void
    {
        try {
            (new OrderLock($this->lockManager))->with($this->order, static function (): never {
                throw new \RuntimeException('Broken');
            });
            $this->fail('The error must reach the engine');
        } catch (\RuntimeException $e) {
            $this->assertSame([], $this->lockManager->locked);
        }
    }

    public function testComesBackLaterWhenAnotherRunTakesLong(): void
    {
        $lock = new OrderLock($this->lockManager);
        $result = null;
        $lock->with($this->order, function () use ($lock, &$result): ActionResult {
            $result = $lock->with($this->order, fn () => $this->fail('Must not work at the same time'));
            return ActionResult::success();
        });

        $this->assertFalse($result->isSuccess());
        $this->assertTrue($result->isRetryable());
        $this->assertStringContainsString('000000042', (string)$result->getError());
    }
}
