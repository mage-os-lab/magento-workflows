<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMsi\Test\Unit;

use Magento\Framework\DataObject;
use MageOS\WorkflowsMsi\Plugin\SourceAssignmentPlugin;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class SourceAssignmentPluginTest extends TestCase
{
    private RecordingEventPublisher $publisher;

    /** @var object connection with the assignments, records the SKUs asked for */
    private object $connection;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
        $this->connection = new class {
            public array $rows = [];
            public array $skus = [];

            public function __call(string $name, array $arguments): self
            {
                if ($name === 'where') {
                    $this->skus = $arguments[1];
                }
                return $this;
            }

            public function fetchAll(): array
            {
                return $this->rows;
            }
        };
    }

    private function plugin(): SourceAssignmentPlugin
    {
        return new SourceAssignmentPlugin($this->publisher, new FakeResourceConnection($this->connection));
    }

    private function row(string $source, string $quantity = '5.0000'): array
    {
        return [
            'sku' => 'BAG',
            'source_code' => $source,
            'quantity' => $quantity,
            'entity_id' => '7',
            'source_name' => ucfirst($source),
        ];
    }

    public function testOnlyNewAndRemovedAssignmentsArePublished(): void
    {
        $this->connection->rows = [$this->row('default'), $this->row('old')];
        $result = $this->plugin()->aroundExecute(
            new \stdClass(),
            function (array $sourceItems): string {
                $this->connection->rows = [$this->row('default', '9.0000'), $this->row('berlin')];
                return 'result';
            },
            [new DataObject(['sku' => 'BAG']), new DataObject(['sku' => 'BAG'])]
        );

        $this->assertSame('result', $result);
        $this->assertSame(['BAG'], $this->connection->skus);
        $this->assertSame(
            ['inventory.source.assigned', 'inventory.source.unassigned'],
            array_column($this->publisher->published, 'event')
        );
        $this->assertSame([
            'entity_id' => 7,
            'sku' => 'BAG',
            'source_code' => 'berlin',
            'source_name' => 'Berlin',
            'source_qty' => 5.0,
            'store_id' => 0,
        ], $this->publisher->published[0]['data']);
        $this->assertSame('old', $this->publisher->published[1]['data']['source_code']);
    }

    public function testServicesThatCallEachOtherPublishOnce(): void
    {
        $plugin = $this->plugin();
        $save = function (): void {
            $this->connection->rows = [$this->row('berlin')];
        };
        $plugin->aroundExecute(
            new \stdClass(),
            static fn (array $skus, array $sources) => $plugin->aroundExecute(new \stdClass(), $save, $skus),
            ['BAG'],
            ['berlin']
        );

        $this->assertCount(1, $this->publisher->published);
    }

    public function testFailedSaveLeavesTheNextOneWorking(): void
    {
        $plugin = $this->plugin();
        try {
            $plugin->aroundExecute(new \stdClass(), static fn () => throw new \RuntimeException('Broken'), ['BAG']);
        } catch (\RuntimeException $exception) {
            $this->assertSame('Broken', $exception->getMessage());
        }
        $plugin->aroundExecute(new \stdClass(), function (): void {
            $this->connection->rows = [$this->row('berlin')];
        }, ['BAG']);

        $this->assertCount(1, $this->publisher->published);
    }
}
