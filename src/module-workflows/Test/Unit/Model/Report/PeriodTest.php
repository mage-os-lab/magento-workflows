<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Report;

use MageOS\Workflows\Model\Report\Period;
use PHPUnit\Framework\TestCase;

class PeriodTest extends TestCase
{
    public function testCalendarDaysAndLeapYearsAreBoundedBeforeTheQuery(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $range = ['period' => 'custom', 'from' => '2024-01-01', 'to' => '2024-12-31'];
        self::assertSame(['2024-01-01', '2024-12-31'], Period::days($range, $zone));
        self::assertSame([], Period::problems($range));
        self::assertSame([], Period::problems(['from' => '{{ trigger.start }}'] + $range));
        foreach ([
            ['to' => '2025-01-01'], ['to' => '2024-02-31'], ['to' => '2023-12-31'], ['from' => ''],
            ['period' => 'unknown'], ['from' => ['x']], ['period' => ['today']],
        ] as $invalid) {
            self::assertTrue([] !== Period::problems($invalid + $range));
        }
        self::assertTrue([] !== Period::problems(['from' => '{{ trigger.start }}'] + $range, false));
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
