<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Aggregation;

use MageOS\Workflows\Model\Aggregation\AggregationConfig;
use MageOS\Workflows\Model\Aggregation\CronSchedule;
use MageOS\Workflows\Model\Aggregation\WindowKeyCalculator;
use PHPUnit\Framework\TestCase;

class WindowKeyCalculatorTest extends TestCase
{
    private WindowKeyCalculator $calculator;

    public function setUp(): void
    {
        $this->calculator = new WindowKeyCalculator(new CronSchedule());
    }

    private function ts(string $utc): int
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->getTimestamp();
    }

    public function testScheduleWindowKeyIsWindowStartInDeclaredTimezone(): void
    {
        $config = AggregationConfig::fromJson(
            '{"mode":"window","window":{"type":"schedule","cron":"0 9 * * *","timezone":"America/New_York"}}'
        );
        $now = $this->ts('2026-07-04 15:00:00'); // 11:00 EDT

        $result = $this->calculator->resolve($config, $now);

        // Window-start instant in the declared timezone, ISO-8601 with offset.
        $this->assertSame('2026-07-04T09:00:00-04:00', $result['window_key']);
        // flush_due is the next cron fire, stored UTC.
        $this->assertSame('2026-07-05 13:00:00', $result['flush_due_at']);
    }

    public function testScheduleWindowKeyIsStableAcrossTheWholeWindow(): void
    {
        $config = AggregationConfig::fromJson(
            '{"mode":"window","window":{"type":"schedule","cron":"0 9 * * *","timezone":"America/New_York"}}'
        );

        // Two different instants within the same daily window compute the same
        // key — so every event converges on one batch row.
        $a = $this->calculator->resolve($config, $this->ts('2026-07-04 14:00:00'));
        $b = $this->calculator->resolve($config, $this->ts('2026-07-04 20:00:00'));

        $this->assertSame($a['window_key'], $b['window_key']);
    }

    public function testIntervalWindowKeyIsOpeningInstantTruncatedToSeconds(): void
    {
        $config = AggregationConfig::fromJson('{"mode":"window","window":{"type":"interval","duration":"PT1H"}}');
        $now = $this->ts('2026-07-04 13:22:07');

        $result = $this->calculator->resolve($config, $now);

        $this->assertSame('2026-07-04T13:22:07Z', $result['window_key']);
        $this->assertSame('2026-07-04 14:22:07', $result['flush_due_at']);
    }

    public function testAnImportLooksUpEachScheduleAndTimeZoneOnlyOncePerMinute(): void
    {
        $schedule = new class extends CronSchedule {
            public int $lookups = 0;

            public function previous(int $ts, string $expression, \DateTimeZone $tz): int
            {
                $this->lookups++;
                return parent::previous($ts, $expression, $tz);
            }

            public function next(int $ts, string $expression, \DateTimeZone $tz): int
            {
                $this->lookups++;
                return parent::next($ts, $expression, $tz);
            }
        };
        $calculator = new WindowKeyCalculator($schedule);
        $now = $this->ts('2026-07-04 15:43:00');
        $schedules = [
            ['0 9 * * *', 'UTC', '2026-07-05 09:00:00'],
            ['0 9 * * *', 'Europe/Berlin', '2026-07-05 07:00:00'],
            ['0 12 * * *', 'UTC', '2026-07-05 12:00:00'],
        ];

        // A consumer can receive different workflows between records of the same import.
        foreach ([0, 1, 59] as $seconds) {
            foreach ($schedules as [$cron, $zone, $due]) {
                $config = AggregationConfig::fromJson(json_encode([
                    'mode' => 'window',
                    'window' => ['type' => 'schedule', 'cron' => $cron, 'timezone' => $zone],
                ], JSON_THROW_ON_ERROR));
                $this->assertSame($due, $calculator->resolve($config, $now + $seconds)['flush_due_at']);
            }
        }
        $this->assertSame(6, $schedule->lookups);

        // A long-running worker forgets old minutes. Replaying one must calculate the same dates.
        $eachMinute = AggregationConfig::fromJson(
            '{"mode":"window","window":{"type":"schedule","cron":"* * * * *","timezone":"UTC"}}'
        );
        $first = $calculator->resolve($eachMinute, $now);
        for ($minute = 1; $minute <= 32; $minute++) {
            $calculator->resolve($eachMinute, $now + 60 * $minute);
        }
        $beforeReplay = $schedule->lookups;
        $this->assertSame($first, $calculator->resolve($eachMinute, $now));
        $this->assertSame($beforeReplay + 2, $schedule->lookups);
    }

    public function testBothOccurrencesOfTheRepeatedHourStartTheirOwnDigest(): void
    {
        $config = AggregationConfig::fromJson(
            '{"mode":"window","window":{"type":"schedule","cron":"0 2 * * *","timezone":"Europe/Berlin"}}'
        );
        $change = $this->ts('2026-10-25 01:00:00');
        $first = $this->calculator->resolve($config, $change - 3600);
        $this->assertSame($first, $this->calculator->resolve($config, $change - 1));
        $second = $this->calculator->resolve($config, $change);

        $this->assertSame('2026-10-25T02:00:00+02:00', $first['window_key']);
        $this->assertSame('2026-10-25 01:00:00', $first['flush_due_at']);
        $this->assertSame('2026-10-25T02:00:00+01:00', $second['window_key']);
        $this->assertSame('2026-10-26 01:00:00', $second['flush_due_at']);
    }

    public function testIntervalDurationMinutes(): void
    {
        $config = AggregationConfig::fromJson('{"mode":"window","window":{"type":"interval","duration":"PT30M"}}');
        $now = $this->ts('2026-07-04 13:00:00');

        $result = $this->calculator->resolve($config, $now);

        $this->assertSame('2026-07-04 13:30:00', $result['flush_due_at']);
    }

    public function testInvalidWindowPolicyThrows(): void
    {
        $config = AggregationConfig::fromJson('{"mode":"window","window":{"type":"quiet"}}');

        $this->expectException(\InvalidArgumentException::class);
        $this->calculator->resolve($config, $this->ts('2026-07-04 13:00:00'));
    }

    public function testScheduleWithoutCronThrows(): void
    {
        $config = AggregationConfig::fromJson('{"mode":"window","window":{"type":"schedule","timezone":"UTC"}}');

        $this->expectException(\InvalidArgumentException::class);
        $this->calculator->resolve($config, $this->ts('2026-07-04 13:00:00'));
    }
}
