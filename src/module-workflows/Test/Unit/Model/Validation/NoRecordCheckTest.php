<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Validation\Check\NoRecordCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class NoRecordCheckTest extends TestCase
{
    private const WAIT = '{"schema":2,"entry":"w","steps":{"w":{"type":"wait",'
        . '"config":{"event":"sales.order.paid","timeout":"P1D"},"on_event":null,"on_timeout":null}}}';

    /**
     * @return string[]
     */
    private function codes(
        string $triggerType,
        string $entityType,
        string $definition = '{"steps":{}}',
        string $triggerRef = 'ref'
    ): array {
        return array_map(
            static fn ($message): string => $message->getCode(),
            (new NoRecordCheck(new StubTriggerRegistry([
                'order.created' => [],
                'customer.deleted' => ['entity' => 'none'],
            ])))->check(
                new ValidationSubject($definition, null, $triggerType, $triggerRef, $entityType),
                new ValidationContext()
            )
        );
    }

    public function testScheduledAndManualWorkflowsCanRunWithoutARecord(): void
    {
        $this->assertSame([], $this->codes('schedule', 'none'));
        $this->assertSame([], $this->codes('manual', 'none'));
    }

    public function testOnlyEventsWithoutARecordFit(): void
    {
        $this->assertSame(['NO_RECORD_EVENT'], $this->codes('event', 'none'));
        $this->assertSame(['NO_RECORD_EVENT'], $this->codes('event', 'none', '{"steps":{}}', 'order.created'));
        $this->assertSame([], $this->codes('event', 'none', '{"steps":{}}', 'customer.deleted'));
    }

    public function testThereIsNoEventToWaitForWithoutARecord(): void
    {
        $this->assertSame(['NO_RECORD_WAIT'], $this->codes('schedule', 'none', self::WAIT));
        $this->assertSame([], $this->codes('schedule', 'sales_order', self::WAIT));
    }
}
