<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Validation\Check\RecordTypeCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Webapi\EntityTypeMetadataProvider;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class RecordTypeCheckTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $steps
     * @return array<string, string|null> message => step
     */
    private function findings(
        string $entityType,
        string $triggerRef = '',
        array $steps = ['end' => ['type' => 'stop']],
        ?string $fanOut = null
    ): array {
        $check = new RecordTypeCheck(
            new StubTriggerRegistry(
                [
                    'sales.order.created' => [],
                    'customer.updated' => ['entity' => 'customer'],
                    'customer.deleted' => ['entity' => 'none'],
                ],
                ['sales_order' => ['label' => 'Order'], 'customer' => ['label' => 'Customer']]
            ),
            new ActionPool([
                'order.hold' => new StubAction('order.hold', 'Hold Order', null, ['sales_order']),
                'notify.email' => new StubAction('notify.email', 'Send Email'),
            ]),
            new EntityTypeMetadataProvider(['none' => 'No record', 'sales_order' => 'Order', 'customer' => 'Customer'])
        );
        $definition = json_encode(['schema' => 5, 'entry' => array_key_first($steps), 'steps' => $steps]);
        $messages = $check->check(
            new ValidationSubject(
                $definition,
                null,
                $triggerRef === '' ? 'manual' : 'event',
                $triggerRef,
                $entityType,
                $fanOut
            ),
            new ValidationContext()
        );
        $findings = [];
        foreach ($messages as $message) {
            $this->assertSame('error', $message->getSeverity());
            $findings[$message->getMessage()] = $message->getStepKey();
        }
        return $findings;
    }

    public function testAWorkflowStartedByHandNeedsARecordTypeWorkflowsKnow(): void
    {
        $this->assertSame([
            'A workflow can\'t run on records of the type "invoice". Choose one of these: none (No record), '
            . 'sales_order (Order), customer (Customer).' => null,
        ], $this->findings('invoice'));
        $this->assertSame([], $this->findings('sales_order'));
        $this->assertSame([], $this->findings('ticket', 'somebody.elses_event'));
    }

    public function testTheTriggerMustBeAboutTheSameKindOfRecord(): void
    {
        $this->assertSame([], $this->findings('sales_order', 'sales.order.created'));
        $this->assertSame([], $this->findings('sales_order', 'somebody.elses_event'));
        $this->assertSame([
            'The trigger and the record type don\'t fit together: the trigger is about "Customer", the workflow about'
            . ' "Order". Choose another trigger or record type.' => null,
        ], $this->findings('sales_order', 'customer.updated'));
        $this->assertSame([
            'The trigger and the record type don\'t fit together: the trigger is about "No record", the workflow about'
            . ' "Customer". Choose another trigger or record type.' => null,
        ], $this->findings('customer', 'customer.deleted'));
    }

    public function testRelatedRecordsAndWorkflowsWithoutARecordHaveTheirOwnChecks(): void
    {
        $this->assertSame([], $this->findings('sales_order', 'customer.updated', fanOut: '{"relation":"x"}'));
        $this->assertSame([], $this->findings('none', 'customer.updated'));
    }

    public function testAWaitStepNeedsAnEventOfTheSameRecord(): void
    {
        $wait = static fn (string $event): array => ['w' => [
            'type' => 'wait',
            'config' => ['event' => $event, 'timeout' => 'P1D'],
            'on_event' => null,
            'on_timeout' => null,
        ]];
        $this->assertSame([], $this->findings('sales_order', '', $wait('sales.order.created')));
        $this->assertSame([
            'This step waits for an event about "Customer", but the workflow is about "Order". Choose another event.'
                => 'w',
        ], $this->findings('sales_order', '', $wait('customer.updated')));
    }

    public function testAnActionMustWorkWithTheRecord(): void
    {
        $steps = [
            'hold' => ['type' => 'action', 'action' => 'order.hold', 'config' => [], 'next' => 'mail'],
            'mail' => ['type' => 'action', 'action' => 'notify.email', 'config' => [], 'next' => null],
        ];
        $this->assertSame([], $this->findings('sales_order', '', $steps));
        $this->assertSame([
            '"Hold Order" doesn\'t work in this workflow: it needs a record of the type "Order", but the workflow is'
            . ' about "Customer". Remove the step or choose another one.' => 'hold',
        ], $this->findings('customer', '', $steps));
        $this->assertSame(1, count($this->findings('none', '', $steps)));
    }

    public function testInsideALoopTheItemCounts(): void
    {
        $this->assertSame([], $this->findings('customer', '', [
            'loop' => ['type' => 'foreach', 'list' => 'trigger.orders', 'body' => 'hold', 'next' => null],
            'hold' => ['type' => 'action', 'action' => 'order.hold', 'config' => [], 'next' => null],
        ]));
    }
}
