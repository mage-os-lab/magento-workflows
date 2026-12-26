<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Test\Unit\Model;

use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\WorkflowsInventory\Model\StockChangeDetector;
use MageOS\WorkflowsInventory\Model\StockChangeOrigin;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingLogger;
use PHPUnit\Framework\TestCase;

class StockChangeDetectorTest extends TestCase
{
    /** @var object connection that returns the prepared rows once */
    private object $connection;

    private RecordingEventPublisher $publisher;

    private RecordingLogger $logger;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
        $this->logger = new RecordingLogger();
        $this->connection = new class {
            public array $rows = [];
            public array $log = [];
            public array $stocks = [];

            public function __call(string $name, array $arguments): self
            {
                // select(), from(), join(), where(), ...
                return $this;
            }

            public function isTableExists(string $table): bool
            {
                return $this->stocks !== [] && $table !== 'inventory_stock_3';
            }

            public function fetchPairs(): array
            {
                return $this->stocks;
            }

            public function fetchAll(): array
            {
                return array_shift($this->rows) ?? [];
            }

            public function delete(string $table): void
            {
                $this->log[] = 'delete ' . $table;
            }

            public function insertOnDuplicate(string $table, array $rows): void
            {
                $this->log[] = 'remember ' . count($rows) . ' in stock ' . $rows[0]['stock_id'];
            }

            public function commit(): void
            {
                $this->log[] = 'commit';
            }

            public function rollBack(): void
            {
                $this->log[] = 'rollback';
            }
        };
    }

    /**
     * @param int[] $thresholds
     */
    private function detect(array $thresholds = [5], ?WorkflowChain $chain = null): void
    {
        $this->publisher->wantedNumbers = $thresholds;
        $resource = new FakeResourceConnection($this->connection);
        (new StockChangeDetector(
            $resource,
            $this->publisher,
            new StockChangeOrigin($resource, $chain ?? new WorkflowChain()),
            new class extends ModuleManager {
                public function __construct()
                {
                }

                public function isEnabled($moduleName)
                {
                    return false;
                }
            },
            $this->logger
        ))->execute();
    }

    private function row(string $from, string $to, int $was = 1, int $is = 1, ?string $changedBy = null): array
    {
        return [
            'product_id' => '7',
            'sku' => 'BAG',
            'qty' => $to,
            'previous_qty' => $from,
            'is_in_stock' => (string) $is,
            'was_in_stock' => (string) $was,
            'changed_by' => $changedBy,
        ];
    }

    private function events(): array
    {
        return array_column($this->publisher->published, 'event');
    }

    public function testQuantityChangeHasBothQuantities(): void
    {
        $this->connection->rows = [[$this->row('10.0000', '8.5000')]];
        $this->detect();

        $this->assertSame([[
            'event' => 'inventory.quantity_changed',
            'data' => [
                'entity_id' => 7,
                'sku' => 'BAG',
                'qty' => 8.5,
                'previous_qty' => 10.0,
                'stock_name' => 'Default Stock',
                'store_id' => 0,
                'qty_change' => -1.5,
            ],
        ]], $this->publisher->published);
        $this->assertSame(['remember 1 in stock 1', 'commit'], $this->connection->log);
    }

    public function testTheSameChangeOfManyProductsIsPublishedAtOnce(): void
    {
        $this->connection->rows = [[$this->row('9.0000', '8.0000'), $this->row('7.0000', '6.0000')]];
        $this->detect();

        $this->assertCount(2, $this->publisher->published);
        $this->assertSame([2], $this->publisher->batches);
    }

    public function testThresholdFiresOnTheWayDownOnly(): void
    {
        $this->connection->rows = [
            [$this->row('6.0000', '5.0000')],
            [$this->row('5.0000', '3.0000')],
            [$this->row('3.0000', '9.0000')],
        ];
        $this->detect();

        $this->assertSame([
            'inventory.quantity_changed',
            'inventory.stock_threshold_crossed',
            'inventory.quantity_changed',
            'inventory.quantity_changed',
        ], $this->events());
        $this->assertSame(5, $this->publisher->published[1]['data']['threshold']);
    }

    public function testEachWorkflowCanHaveItsOwnThreshold(): void
    {
        $this->connection->rows = [[$this->row('12.0000', '4.0000')], [$this->row('4.0000', '2.0000')]];
        $this->detect([10, 5, 3]);

        $crossed = array_filter(
            $this->publisher->published,
            static fn (array $event): bool => $event['event'] === 'inventory.stock_threshold_crossed'
        );
        $this->assertSame([10, 5, 3], array_column(array_column($crossed, 'data'), 'threshold'));
    }

    public function testSoldOutAndBackInStock(): void
    {
        $this->connection->rows = [
            [$this->row('1.0000', '0.0000', 1, 0)],
            // The status alone, for example a configurable product
            [$this->row('0.0000', '0.0000', 0, 1)],
        ];
        $this->detect();

        $this->assertSame([
            'inventory.quantity_changed',
            'inventory.out_of_stock',
            'inventory.back_in_stock',
        ], $this->events());
    }

    public function testEveryStockWithAnIndexIsChecked(): void
    {
        $this->connection->stocks = [1 => 'Default Stock', 2 => 'Europe', 3 => 'Not indexed yet'];
        $this->connection->rows = [[], [$this->row('2.0000', '1.0000')]];
        $this->detect();

        $this->assertSame('Europe', $this->publisher->published[0]['data']['stock_name']);
        $this->assertSame(['remember 1 in stock 2', 'commit'], $this->connection->log);
    }

    public function testAChangeByAWorkflowCarriesItsChain(): void
    {
        $chain = new WorkflowChain();
        $this->publisher = new class ($chain) extends RecordingEventPublisher {
            public array $chains = [];

            public function __construct(private readonly WorkflowChain $chain)
            {
                parent::__construct();
            }

            public function publish(string $eventName, array $data): void
            {
                $this->chains[] = $this->chain->get();
            }
        };
        $this->connection->rows = [[
            $this->row('9.0000', '8.0000', 1, 1, time() - 60 . ':4,7'),
            $this->row('9.0000', '8.0000', 1, 1, time() - 3600 . ':4,7'),
            $this->row('9.0000', '8.0000'),
        ]];
        $this->detect([5], $chain);

        $this->assertSame([[4, 7], [], []], $this->publisher->chains);
        $this->assertSame([], $chain->get());
    }

    public function testFailureRollsBackAndIsLogged(): void
    {
        $this->publisher = new RecordingEventPublisher(new \TypeError('Broken'));
        $this->connection->rows = [[$this->row('2.0000', '1.0000')]];
        $this->detect();

        $this->assertSame(['remember 1 in stock 1', 'rollback'], $this->connection->log);
        $this->assertStringContainsString('Broken', $this->logger->allMessages());
    }

    public function testOnlyUsedTriggersArePublished(): void
    {
        $this->publisher = new class extends RecordingEventPublisher {
            public function isUsed(string $eventName): bool
            {
                return $eventName === 'inventory.out_of_stock';
            }
        };
        $this->connection->rows = [[$this->row('9.0000', '0.0000', 1, 0)]];
        $this->detect();

        $this->assertSame(['inventory.out_of_stock'], $this->events());
    }

    public function testUnusedTriggersOnlyForgetTheState(): void
    {
        $this->publisher = new class extends RecordingEventPublisher {
            public function isUsed(string $eventName): bool
            {
                return false;
            }
        };
        $this->connection->rows = [[$this->row('2.0000', '1.0000')]];
        $this->detect();

        $this->assertSame(['delete mageos_workflow_stock_state'], $this->connection->log);
        $this->assertSame([], $this->publisher->published);
    }
}
