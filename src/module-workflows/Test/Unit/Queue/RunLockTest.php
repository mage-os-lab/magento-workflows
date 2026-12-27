<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Queue;

use MageOS\Workflows\Model\Queue\RunLock;
use MageOS\Workflows\Test\Unit\Stub\StubLockManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class RunLockTest extends TestCase
{
    public function testARunIsWorkedOnOnceAtATime(): void
    {
        $locks = new StubLockManager();
        $lock = new RunLock($locks, new NullLogger());
        $log = [];

        $lock->with(7, function () use ($lock, &$log): void {
            $log[] = 'first';
            $lock->with(7, function () use (&$log): void {
                $log[] = 'second copy';
            });
            $lock->with(8, function () use (&$log): void {
                $log[] = 'another run';
            });
        });
        $lock->with(7, function () use (&$log): void {
            $log[] = 'later';
        });

        $this->assertSame(['first', 'another run', 'later'], $log);
        $this->assertSame([], $locks->locked);
    }

    public function testAnErrorGivesTheRunFree(): void
    {
        $locks = new StubLockManager();
        try {
            (new RunLock($locks, new NullLogger()))->with(7, static fn () => throw new \RuntimeException('database gone'));
        } catch (\RuntimeException $e) {
            $this->assertSame('database gone', $e->getMessage());
        }
        $this->assertSame([], $locks->locked);
    }
}
