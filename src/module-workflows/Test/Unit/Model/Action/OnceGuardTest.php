<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Action;

use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\ResourceModel\WorkflowExecution;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class OnceGuardTest extends TestCase
{
    private object $resource;
    private OnceGuard $guard;

    public function setUp(): void
    {
        $this->resource = new class extends WorkflowExecution {
            /** @var array<string, mixed> stored keys => execution ID */
            public array $rows = [];
            public array $log = [];
            private array $before = [];

            public function __construct()
            {
            }

            public function getConnection()
            {
                return $this;
            }

            public function getTable($tableName): string
            {
                return $tableName;
            }

            public function insertArray(string $table, array $columns, array $data, int $strategy): int
            {
                [$key, $executionId] = $data[0];
                if (isset($this->rows[$key])) {
                    return 0;
                }
                $this->rows[$key] = $executionId ?? 'none';
                return 1;
            }

            public function delete($table, array $where = [])
            {
                unset($this->rows[$where['dedupe_key = ?']]);
            }

            public function beginTransaction()
            {
                $this->log[] = 'begin';
                $this->before = $this->rows;
                return $this;
            }

            public function commit()
            {
                $this->log[] = 'commit';
                return $this;
            }

            public function rollBack()
            {
                $this->log[] = 'rollBack';
                $this->rows = $this->before;
                return $this;
            }
        };
        $this->guard = new OnceGuard($this->resource);
    }

    public function testAStepIsClaimedOnceUntilItIsReleased(): void
    {
        $this->assertTrue($this->guard->claim($this->ctx(), 'a'));
        $this->assertFalse($this->guard->claim($this->ctx(), 'a'));
        $this->assertTrue($this->guard->claim($this->ctx(), 'A'), 'step keys are case-sensitive');

        $this->guard->release($this->ctx(), 'a');
        $this->assertTrue($this->guard->claim($this->ctx(), 'a'));
    }

    public function testEveryItemOfALoopCounts(): void
    {
        $ctx = $this->ctx();
        foreach ([[0, true], [1, true], [1, false]] as [$iteration, $expected]) {
            $ctx->enterItem($iteration, ['id' => 5]);
            $this->assertSame($expected, $this->guard->claim($ctx, 'a'));
            $ctx->leaveItem([]);
        }
    }

    public function testFirstLineIsDistinctForEachOrderAndReplayIsSafe(): void
    {
        $ctx = $this->ctx();
        foreach ([[0, true], [1, true], [1, false]] as [$order, $expected]) {
            $ctx->enterItem($order, ['id' => 5]);
            $ctx->enterItem(0, ['sku' => 'same']);
            $this->assertSame($expected, $this->guard->claim($ctx, 'a'));
            $ctx->leaveItem([]);
            $ctx->leaveItem([]);
        }
    }

    public function testWorkAndMemoryAreStoredTogether(): void
    {
        $this->assertSame(500, $this->guard->once($this->ctx(), 'a', static fn (): int => 500));
        $this->assertNull($this->guard->once($this->ctx(), 'a', static fn (): int => 501));
        $this->assertSame(['begin', 'commit', 'begin', 'commit'], $this->resource->log);
    }

    public function testFailedWorkCanBeRepeated(): void
    {
        try {
            $this->guard->once($this->ctx(), 'a', static fn () => throw new \RuntimeException('Deadlock'));
            $this->fail('The caller has to know');
        } catch (\RuntimeException $e) {
            $this->assertSame('Deadlock', $e->getMessage());
        }
        $this->assertSame(['begin', 'rollBack'], $this->resource->log);
        $this->assertSame(500, $this->guard->once($this->ctx(), 'a', static fn (): int => 500));
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 42));
    }
}
