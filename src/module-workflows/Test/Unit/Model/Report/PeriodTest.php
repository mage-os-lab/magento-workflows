<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Report;

use MageOS\Workflows\Model\Report\CalendarGroup;
use MageOS\Workflows\Model\Report\Period;
use MageOS\Workflows\Model\Report\QueryPeriod;
use MageOS\Workflows\Model\Report\QueryWords;
use PHPUnit\Framework\TestCase;

class PeriodTest extends TestCase
{
    public function testLocalWeeksAndFullCalendarYearsMayStartInAnotherYear(): void
    {
        $today = new \DateTimeImmutable('2025-01-01', new \DateTimeZone('Pacific/Auckland'));
        self::assertSame(['2024-12-30', '2025-01-01'], Period::preset('this_week', $today));
        self::assertSame(['2024-12-23', '2024-12-29'], Period::preset('last_week', $today));
        self::assertSame(['2024-01-01', '2024-12-31'], Period::preset('last_year', $today));
        self::assertSame(['2024-01-02', '2024-12-31'], Period::preset('last_365_days', $today));
        self::assertSame(['2024-11-02', '2024-12-01'], Period::preset('previous_30_days', $today));
        self::assertSame(['2024-10-03', '2024-12-31'], Period::preset('last_90_days', $today));
        self::assertSame(['2024-03-25', '2024-03-31'], Period::preset('this_week', $today->modify('2024-03-31')));
    }

    public function testPartialPeriodsHaveTheSameKeysAsFullPeriods(): void
    {
        $weeks = CalendarGroup::keys('week', '2024-12-31', '2025-01-06');
        self::assertSame(['2024-12-30', '2025-01-06'], iterator_to_array($weeks));
        $quarters = CalendarGroup::keys('quarter', '2024-08-31', '2025-04-01');
        self::assertSame(['2024-Q3', '2024-Q4', '2025-Q1', '2025-Q2'], iterator_to_array($quarters));
        self::assertSame(['2024', '2025'], iterator_to_array(CalendarGroup::keys('year', '2024-12-31', '2025-01-01')));
        self::assertSame(CalendarGroup::NAMES, array_keys(CalendarGroup::labels()));
    }

    public function testCalendarDaysAndLeapYearsAreBoundedBeforeTheQuery(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $range = ['period' => 'custom', 'from' => '2024-01-01', 'to' => '2024-12-31'];
        self::assertSame(['2024-01-01', '2024-12-31'], Period::days($range, $zone));
        self::assertSame([], Period::problems($range));
        self::assertSame([], Period::problems(['from' => '{{ trigger.start }}'] + $range));
        foreach ([
            ['to' => '2025-01-02'], ['to' => '2024-02-31'], ['to' => '2023-12-31'], ['from' => ''],
            ['period' => 'unknown'], ['from' => ['x']], ['period' => ['today']],
        ] as $invalid) {
            self::assertTrue([] !== Period::problems($invalid + $range));
        }
        self::assertTrue([] !== Period::problems(['from' => '{{ trigger.start }}'] + $range, false));
    }

    public function testTheDayAYearAgoWorksAcrossFebruary29(): void
    {
        foreach (['2027-12-28', '2028-02-29', '2028-12-28', '2029-02-28'] as $today) {
            $range = QueryPeriod::read(QueryWords::read('SINCE -1y'), new \DateTimeImmutable($today));
            self::assertSame($today, $range['to']);
            $days = iterator_to_array(CalendarGroup::keys('day', $range['from'], $range['to']));
            self::assertSame([$range['from'], $today], [reset($days), end($days)]);
        }
    }

    public function testLocalDaysAreGroupedAcrossTheTwoClockChangesWithoutDatabaseTimeZoneTables(): void
    {
        $expression = Period::localDate('main.created_at', '2024-01-01', '2024-12-31', new \DateTimeZone('Europe/Berlin'));
        self::assertStringContainsString('2024-03-31 01:00:00', $expression);
        self::assertStringContainsString('2024-10-27 01:00:00', $expression);
        self::assertStringContainsString('7200', $expression);
        self::assertStringContainsString('3600', $expression);
        $utc = Period::localDate('main.created_at', '2024-01-01', '2024-01-02', new \DateTimeZone('UTC'));
        self::assertSame('DATE(main.created_at)', $utc);
    }
}
