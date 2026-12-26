<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Test\Unit\Model;

use MageOS\WorkflowsMago\Model\RunPeriod;
use PHPUnit\Framework\TestCase;

class RunPeriodTest extends TestCase
{
    public function testTheWholeDayWhenTheClocksChange(): void
    {
        $zone = new \DateTimeZone('Europe/Berlin');
        $spring = RunPeriod::bounds('today', new \DateTimeImmutable('2026-03-29 12:00', $zone));
        self::assertSame('2026-03-28 23:00:00', $spring['from']);
        self::assertSame('2026-03-29 22:00:00', $spring['before']);
        self::assertSame('2026-03-29 (Europe/Berlin)', $spring['label']);

        $autumn = RunPeriod::bounds('yesterday', new \DateTimeImmutable('2026-10-26 12:00', $zone));
        self::assertSame('2026-10-24 22:00:00', $autumn['from']);
        self::assertSame('2026-10-25 23:00:00', $autumn['before']);
    }

    public function testCalendarWeeksAndMonthsUseLocalDates(): void
    {
        $now = new \DateTimeImmutable('2026-01-01 01:00', new \DateTimeZone('UTC'));
        $labels = [
            'today' => '2026-01-01',
            'yesterday' => '2025-12-31',
            'this_week' => '2025-12-29 to 2026-01-01',
            'last_week' => '2025-12-22 to 2025-12-28',
            'last_7_days' => '2025-12-26 to 2026-01-01',
            'this_month' => '2026-01-01',
            'last_month' => '2025-12-01 to 2025-12-31',
            'last_30_days' => '2025-12-03 to 2026-01-01',
        ];
        self::assertSame(RunPeriod::OPTIONS, array_keys($labels));
        foreach ($labels as $period => $dates) {
            self::assertSame($dates . ' (UTC)', RunPeriod::bounds($period, $now)['label']);
        }
    }
}
