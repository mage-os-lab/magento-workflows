<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Model;

use MageOS\WorkflowsScheduler\Model\Schedule;
use PHPUnit\Framework\TestCase;

if (!class_exists(\Cron\CronExpression::class)) {
    require_once __DIR__ . '/../../../../../dev/tests/shims/Cron/CronExpression.php';
}

class ScheduleTest extends TestCase
{
    /**
     * @return string[] upcoming runs as "Y-m-d H:i T"
     */
    private function runs(string|array $triggerRef, string $after, int $count = 5, string $timezone = 'Europe/Berlin'): array
    {
        $timezone = new \DateTimeZone($timezone);
        $schedule = Schedule::fromTriggerRef(is_array($triggerRef) ? (string) json_encode($triggerRef) : $triggerRef);

        return array_map(
            static fn (\DateTimeImmutable $run): string => $run->format('Y-m-d H:i T'),
            $schedule->getUpcoming(new \DateTimeImmutable($after, $timezone), $timezone, $count)
        );
    }

    public function testOnceRunsOnceAndNeverAgain(): void
    {
        $rule = ['rules' => [['every' => 'once', 'date' => '2026-12-24', 'at' => '09:00']]];

        $this->assertSame(['2026-12-24 09:00 CET'], $this->runs($rule, '2026-12-24 08:59:59'));
        $this->assertSame([], $this->runs($rule, '2026-12-24 09:00:00'));
    }

    public function testDailyKeepsItsWallClockTimeAcrossDaylightSaving(): void
    {
        $rule = ['rules' => [['every' => 'day', 'at' => '09:00']]];

        $this->assertSame(
            ['2027-03-27 09:00 CET', '2027-03-28 09:00 CEST'],
            $this->runs($rule, '2027-03-26 12:00', 2)
        );
        $this->assertSame(
            ['2026-10-24 09:00 CEST', '2026-10-25 09:00 CET'],
            $this->runs($rule, '2026-10-23 12:00', 2)
        );
    }

    public function testATimeThatIsSkippedInSpringRunsAnHourLater(): void
    {
        $this->assertSame(
            ['2027-03-27 02:30 CET', '2027-03-28 03:30 CEST', '2027-03-29 02:30 CEST'],
            $this->runs(['rules' => [['every' => 'day', 'at' => '02:30']]], '2027-03-26 12:00', 3)
        );
    }

    public function testATimeThatComesTwiceInAutumnRunsOnce(): void
    {
        $expected = ['2026-10-25 02:30 CEST', '2026-10-26 02:30 CET'];

        $this->assertSame($expected, $this->runs(['rules' => [['every' => 'day', 'at' => '02:30']]], '2026-10-24 12:00', 2));
        $this->assertSame($expected, $this->runs('30 2 * * *', '2026-10-24 12:00', 2), 'cron expression');
    }

    public function testEveryHourMeansEveryRealHour(): void
    {
        $expected = ['2026-10-25 01:15 CEST', '2026-10-25 02:15 CEST', '2026-10-25 02:15 CET', '2026-10-25 03:15 CET'];

        $this->assertSame(
            $expected,
            $this->runs(['rules' => [['every' => 'hour', 'minute' => 15]]], '2026-10-25 00:30', 4)
        );
        $this->assertSame($expected, $this->runs('15 * * * *', '2026-10-25 00:30', 4), 'cron expression');
    }

    public function testEveryFewHoursCountsFromMidnight(): void
    {
        $this->assertSame(
            ['2026-10-25 00:00 CEST', '2026-10-25 02:00 CEST', '2026-10-25 04:00 CET'],
            $this->runs(['rules' => [['every' => 'hour', 'interval' => 2]]], '2026-10-24 23:10', 3)
        );
    }

    public function testWeekdays(): void
    {
        $this->assertSame(
            ['2026-12-25 09:00 CET', '2026-12-28 09:00 CET', '2027-01-01 09:00 CET'],
            $this->runs(['rules' => [['every' => 'week', 'days' => [1, 5], 'at' => '09:00']]], '2026-12-24 12:00', 3)
        );
        $sunday = ['2026-12-27 09:00 CET'];
        foreach ([0, 7] as $day) {
            $this->assertSame(
                $sunday,
                $this->runs(['rules' => [['every' => 'week', 'days' => [$day], 'at' => '09:00']]], '2026-12-24 12:00', 1)
            );
        }
    }

    public function testIntervalsCountFromTheStartDate(): void
    {
        $this->assertSame(
            ['2027-01-04 09:00 CET', '2027-01-07 09:00 CET', '2027-01-10 09:00 CET'],
            $this->runs(
                ['rules' => [['every' => 'day', 'interval' => 3, 'date' => '2027-01-04', 'at' => '09:00']]],
                '2026-12-24 12:00',
                3
            )
        );
        $this->assertSame(
            ['2027-01-07 09:00 CET', '2027-01-18 09:00 CET', '2027-01-21 09:00 CET'],
            $this->runs(
                ['rules' => [
                    ['every' => 'week', 'interval' => 2, 'days' => [1, 4], 'date' => '2027-01-05', 'at' => '09:00'],
                ]],
                '2026-12-24 12:00',
                3
            )
        );
        $this->assertSame(
            ['2027-02-10 09:00 CET', '2027-05-10 09:00 CEST'],
            $this->runs(
                ['rules' => [
                    ['every' => 'month', 'interval' => 3, 'day_of_month' => 10, 'date' => '2026-11-20', 'at' => '09:00'],
                ]],
                '2026-12-24 12:00',
                2
            )
        );
    }

    public function testMonthlyOnDay31RunsOnTheLastDayOfShortMonths(): void
    {
        $this->assertSame(
            ['2027-01-31 08:00 CET', '2027-02-28 08:00 CET', '2027-03-31 08:00 CEST', '2027-04-30 08:00 CEST'],
            $this->runs(
                ['rules' => [['every' => 'month', 'day_of_month' => 31, 'at' => '08:00']]],
                '2027-01-01 00:00',
                4
            )
        );
    }

    public function testSeveralRulesAreMergedAndTheEndDateIsIncluded(): void
    {
        $this->assertSame(
            ['2026-12-24 18:00 CET', '2026-12-25 09:00 CET', '2026-12-25 18:00 CET'],
            $this->runs(
                [
                    'rules' => [['every' => 'day', 'at' => '18:00'], ['every' => 'day', 'at' => '09:00']],
                    'until' => '2026-12-25',
                ],
                '2026-12-24 12:00'
            )
        );
    }

    public function testRulesThatMeetRunOnce(): void
    {
        $this->assertSame(
            ['2026-12-25 09:00 CET', '2026-12-26 09:00 CET'],
            $this->runs(
                ['rules' => [['every' => 'day', 'at' => '09:00'], ['every' => 'week', 'days' => [5], 'at' => '09:00']]],
                '2026-12-24 12:00',
                2
            )
        );
    }

    public function testBrokenSchedulesAreRejected(): void
    {
        $broken = [
            'not a cron',
            '{"rules":[]}',
            '{"rules":[{"every":"minute"}]}',
            '{"rules":[{"every":"once","at":"09:00"}]}',
            '{"rules":[{"every":"once","date":"2026-02-30","at":"09:00"}]}',
            '{"rules":[{"every":"once","date":"2038-02-01","at":"09:00"}]}',
            '{"rules":[{"every":"day","date":"9999-12-31","at":"09:00"}]}',
            '{"rules":[{"every":"day","at":"9"}]}',
            '{"rules":[{"every":"day","at":"24:00"}]}',
            '{"rules":[{"every":"week","at":"09:00","days":[]}]}',
            '{"rules":[{"every":"week","at":"09:00","days":[8]}]}',
            '{"rules":[{"every":"month","at":"09:00","day_of_month":32}]}',
            '{"rules":[{"every":"hour","minute":60}]}',
            '{"rules":[{"every":"hour","interval":0}]}',
            '{"rules":[{"every":"day","at":"09:00","interval":400}]}',
            '{"rules":[{"every":"day","at":"09:00"}],"until":"soon"}',
            '{broken',
            (string) json_encode(['rules' => array_fill(0, 11, ['every' => 'day', 'at' => '09:00'])]),
        ];
        foreach ($broken as $triggerRef) {
            try {
                Schedule::fromTriggerRef($triggerRef);
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue($e->getMessage() !== '');
                continue;
            }
            $this->fail('Accepted: ' . $triggerRef);
        }
    }
}
