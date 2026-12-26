<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\WorkflowsRma\Model\ReturnEvents;
use MageOS\WorkflowsRma\Model\ReturnPayload;
use MageOS\WorkflowsRma\Observer\ReturnObserver;
use MageOS\WorkflowsRma\Test\Unit\Stub\FakeReturn;
use MageOS\WorkflowsRma\Test\Unit\Stub\FakeStatusResolver;
use MageOS\WorkflowsTriggersCore\Service\AfterCommit;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class ReturnObserverTest extends TestCase
{
    private const NEW = 1;
    private const APPROVED = 2;
    private const REJECTED = 3;
    private const RECEIVED = 4;
    private const CANCELED = 5;
    private const RESOLVED = 6;
    private const CUSTOM = 7;

    /**
     * @return string[] the events of a new (no old status) or changed return
     */
    private function events(int $newStatus, ?int $oldStatus = null): array
    {
        $publisher = new RecordingEventPublisher();
        $payload = new class extends ReturnPayload {
            public function __construct()
            {
            }

            public function build(int $returnId): ?array
            {
                return ['entity_id' => $returnId, 'order_id' => 11];
            }
        };
        $observer = new ReturnObserver(
            new ReturnEvents(
                $publisher,
                new AfterCommit(new FakeResourceConnection(new FakeConnection())),
                $payload
            ),
            new FakeStatusResolver()
        );
        $return = new FakeReturn(['status_id' => $newStatus]);

        $observer->execute(new Observer([
            'event' => new Event(['rma' => $return] + ($oldStatus === null ? [] : ['old_status_id' => $oldStatus])),
        ]));
        foreach ($publisher->published as $event) {
            $this->assertSame(['entity_id' => 12, 'order_id' => 11], $event['data']);
        }
        return array_map(
            static fn (string $event): string => str_replace('sales.return.', '', $event),
            array_column($publisher->published, 'event')
        );
    }

    public function testNewReturns(): void
    {
        $this->assertSame(['requested'], $this->events(self::NEW));
        $this->assertSame(['requested', 'approved'], $this->events(self::APPROVED));
    }

    public function testEveryStatusHasItsEvent(): void
    {
        $this->assertSame(['approved'], $this->events(self::APPROVED, self::NEW));
        $this->assertSame(['declined'], $this->events(self::REJECTED, self::NEW));
        $this->assertSame(['processed'], $this->events(self::RECEIVED, self::APPROVED));
        $this->assertSame(['canceled'], $this->events(self::CANCELED, self::NEW));
        $this->assertSame(['closed'], $this->events(self::RESOLVED, self::RECEIVED));
        $this->assertSame([], $this->events(self::CUSTOM, self::NEW));
    }

    public function testLeavingAFinalStatusReopens(): void
    {
        $this->assertSame(['reopened'], $this->events(self::CUSTOM, self::RESOLVED));
        $this->assertSame(['reopened', 'approved'], $this->events(self::APPROVED, self::REJECTED));
        $this->assertSame(['closed'], $this->events(self::RESOLVED, self::REJECTED));
    }
}
