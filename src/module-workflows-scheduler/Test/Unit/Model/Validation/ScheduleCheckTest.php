<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsScheduler\Model\Validation\ScheduleCheck;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FixedScheduleStore;
use PHPUnit\Framework\TestCase;

if (!class_exists(\Cron\CronExpression::class)) {
    require_once __DIR__ . '/../../../../../../dev/tests/shims/Cron/CronExpression.php';
}

class ScheduleCheckTest extends TestCase
{
    /**
     * @return string[] "severity code"
     */
    private function check(string $triggerRef, bool $enabled = false, string $triggerType = 'schedule'): array
    {
        $messages = (new ScheduleCheck(new FixedScheduleStore()))->check(
            new ValidationSubject('{}', null, $triggerType, $triggerRef, 'none', null, $enabled),
            new ValidationContext()
        );
        return array_map(static fn ($message): string => $message->getSeverity() . ' ' . $message->getCode(), $messages);
    }

    public function testAcceptsWorkingSchedules(): void
    {
        $this->assertSame([], $this->check('0 9 * * *', true));
        $this->assertSame([], $this->check('{"rules":[{"every":"day","at":"09:00"}]}', true));
    }

    public function testRejectsBrokenSchedules(): void
    {
        $this->assertSame(['error SCHEDULE_INVALID'], $this->check('every day'));
        $this->assertSame(['error SCHEDULE_INVALID'], $this->check('{"rules":[{"every":"week","at":"09:00"}]}'));
    }

    public function testAnEnabledWorkflowNeedsARunInTheFuture(): void
    {
        $past = '{"rules":[{"every":"once","date":"2020-01-01","at":"09:00"}]}';

        $this->assertSame(['warning SCHEDULE_OVER'], $this->check($past));
        $this->assertSame(['error SCHEDULE_OVER'], $this->check($past, true));
    }

    public function testLeavesMissingSchedulesAndOtherTriggersAlone(): void
    {
        $this->assertSame([], $this->check(''));
        $this->assertSame([], $this->check('sales.order.created', true, 'event'));
    }
}
