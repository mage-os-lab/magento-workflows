<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Model;

use MageOS\WorkflowsScheduler\Model\SchedulePlanner;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FixedScheduleStore;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\InMemoryScheduleState;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\WorkflowStub;
use PHPUnit\Framework\TestCase;

if (!class_exists(\Cron\CronExpression::class)) {
    require_once __DIR__ . '/../../../../../dev/tests/shims/Cron/CronExpression.php';
}

class SchedulePlannerTest extends TestCase
{
    private const DAILY = '{"rules":[{"every":"day","at":"09:00"}]}';

    private InMemoryScheduleState $state;
    private FixedScheduleStore $store;
    private SchedulePlanner $planner;

    public function setUp(): void
    {
        $this->state = new InMemoryScheduleState();
        $this->store = new FixedScheduleStore('Europe/Berlin');
        $this->planner = new SchedulePlanner($this->state, $this->store);
    }

    private function workflow(string $triggerRef = self::DAILY): WorkflowStub
    {
        return new WorkflowStub(['workflow_id' => 1, 'trigger_ref' => $triggerRef]);
    }

    private function berlin(string $time): \DateTimeImmutable
    {
        return new \DateTimeImmutable($time, new \DateTimeZone('Europe/Berlin'));
    }

    /**
     * @return string|null planned time of the run that started
     */
    private function tick(string $time, ?WorkflowStub $workflow = null): ?string
    {
        return $this->planner->claimDueRun($workflow ?? $this->workflow(), $this->berlin($time))['payload']['scheduled_at']
            ?? null;
    }

    public function testRunsOnceWhenDue(): void
    {
        $this->planner->plan($this->workflow(), $this->berlin('2026-12-24 08:59:50'));

        $this->assertNull($this->tick('2026-12-24 08:59:58'));
        $this->assertSame('2026-12-24 09:00:00', $this->tick('2026-12-24 09:00:02'));
        $this->assertNull($this->tick('2026-12-24 09:00:40'), 'a second cron process in the same minute');
        $this->assertNull($this->tick('2026-12-24 09:01:02'));
        $this->assertSame('2026-12-25 09:00:00', $this->tick('2026-12-25 09:00:02'));
    }

    public function testALateCronCatchesUpWithOneRun(): void
    {
        $this->planner->plan($this->workflow(), $this->berlin('2026-12-24 08:00'));

        $this->assertSame('2026-12-24 09:00:00', $this->tick('2026-12-24 09:17:00'));
        $this->assertSame('2026-12-25 09:00:00', $this->tick('2026-12-28 13:00:00'), 'three days without cron');
        $this->assertNull($this->tick('2026-12-28 13:01:00'));
        $this->assertSame('2026-12-29 09:00:00', $this->tick('2026-12-29 09:00:00'));
    }

    public function testKnowsThePreviousRun(): void
    {
        $this->planner->plan($this->workflow(), $this->berlin('2026-12-24 08:00'));
        $this->tick('2026-12-24 09:00:02');

        $run = $this->planner->claimDueRun($this->workflow(), $this->berlin('2026-12-25 09:00:01'));

        $this->assertSame('2026-12-24 09:00:02', $run['payload']['last_run_at']);
    }

    public function testOnceRunsExactlyOnce(): void
    {
        $once = $this->workflow('{"rules":[{"every":"once","date":"2026-12-24","at":"09:00"}]}');
        $this->planner->plan($once, $this->berlin('2026-12-24 08:00'));

        $this->assertSame('2026-12-24 09:00:00', $this->tick('2026-12-24 09:05:00', $once));
        $this->assertNull($this->tick('2026-12-24 09:06:00', $once));
        $this->planner->plan($once, $this->berlin('2026-12-24 09:07:00'));
        $this->assertNull($this->tick('2027-12-24 09:00:00', $once), 'saved again while it is on');
    }

    public function testRunsOfAPausedWorkflowAreNotMadeUp(): void
    {
        $this->planner->plan($this->workflow(), $this->berlin('2026-12-24 08:00'));
        $this->planner->cancel(1);
        $this->planner->plan($this->workflow(), $this->berlin('2026-12-26 12:00'));

        $this->assertNull($this->tick('2026-12-26 12:01'));
        $this->assertSame('2026-12-27 09:00:00', $this->tick('2026-12-27 09:00'));
    }

    public function testANewScheduleOrTimeZoneIsPlannedAgain(): void
    {
        $this->planner->plan($this->workflow(), $this->berlin('2026-12-24 08:00'));
        $changed = $this->workflow('0 12 * * *');
        $this->planner->plan($changed, $this->berlin('2026-12-24 08:30'));
        $this->assertNull($this->tick('2026-12-24 09:00', $changed));
        $this->assertSame('2026-12-24 12:00:00', $this->tick('2026-12-24 12:00', $changed));

        $this->store->timezone = 'America/New_York';
        $this->assertNull($this->tick('2026-12-25 12:00', $changed));
        $this->assertSame('2026-12-25 12:00:00', $this->tick('2026-12-25 18:00', $changed), 'noon in New York');
    }

    public function testAWorkflowTheObserverNeverSawIsPlannedByTheCron(): void
    {
        $this->assertSame('2026-12-24 09:00:00', $this->tick('2026-12-24 09:00:30'));
    }
}
