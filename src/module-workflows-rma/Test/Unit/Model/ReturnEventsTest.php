<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Model;

use MageOS\WorkflowsRma\Model\ReturnEvents;
use MageOS\WorkflowsRma\Model\ReturnPayload;
use MageOS\WorkflowsTriggersCore\Service\AfterCommit;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class ReturnEventsTest extends TestCase
{
    private RecordingEventPublisher $publisher;
    private \ArrayObject $items;
    private ReturnEvents $events;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
        $this->items = new \ArrayObject();
        $payload = new class ($this->items) extends ReturnPayload {
            public function __construct(private readonly \ArrayObject $savedItems)
            {
            }

            public function build(int $returnId): ?array
            {
                return ['entity_id' => $returnId, 'items' => $this->savedItems->getArrayCopy()];
            }
        };
        $this->events = new ReturnEvents(
            $this->publisher,
            new AfterCommit(new FakeResourceConnection(new FakeConnection())),
            $payload
        );
    }

    public function testWaitsForTheItemsOfAReturn(): void
    {
        $result = $this->events->hold(function (): string {
            $this->events->publish(['sales.return.requested'], 12);
            $this->assertSame([], $this->publisher->published);
            $this->items->append('a bag');
            return 'saved';
        });

        $this->assertSame('saved', $result);
        $this->assertSame(
            [['event' => 'sales.return.requested', 'data' => ['entity_id' => 12, 'items' => ['a bag']]]],
            $this->publisher->published
        );
        $this->events->publish(['sales.return.approved'], 12);
        $this->assertCount(2, $this->publisher->published);
    }

    public function testAFailureAfterTheReturnWasSavedKeepsItsEvent(): void
    {
        try {
            $this->events->hold(function (): void {
                $this->events->publish(['sales.return.requested'], 12);
                throw new \RuntimeException('Item is not eligible');
            });
            $this->fail('The caller has to see the exception');
        } catch (\RuntimeException) {
            $this->assertCount(1, $this->publisher->published);
        }
    }
}
