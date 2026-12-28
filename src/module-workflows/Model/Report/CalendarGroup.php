<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

/** One calendar for SQL grouping and time-series rows without any source records. */
class CalendarGroup
{
    public const NAMES = ['day', 'week', 'month', 'quarter', 'year'];

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            'day' => (string) __('Day'),
            'week' => (string) __('Week starting Monday'),
            'month' => (string) __('Month'),
            'quarter' => (string) __('Quarter'),
            'year' => (string) __('Year'),
        ];
    }

    /** The expression operates on the local calendar date from Period::localDate. */
    public static function expression(string $group, string $day): string
    {
        return match ($group) {
            'day' => $day,
            'week' => "DATE_SUB($day, INTERVAL WEEKDAY($day) DAY)",
            'month' => "LEFT($day, 7)",
            'quarter' => "CONCAT(YEAR($day), '-Q', QUARTER($day))",
            'year' => "LEFT($day, 4)",
            default => throw new \InvalidArgumentException('Unknown report group'),
        };
    }

    /**
     * Only the label of the first period may predate the selected range.
     * The original dates still bound the source rows in the database.
     *
     * @return \Generator<int, string>
     */
    public static function keys(string $group, string $from, string $to): \Generator
    {
        $zone = new \DateTimeZone('UTC');
        $date = new \DateTimeImmutable($from, $zone);
        $last = new \DateTimeImmutable($to, $zone);
        $first = $date->modify('first day of this month');
        $back = ((int) $date->format('n') - 1) % 3;
        [$date, $step, $format] = match ($group) {
            'day' => [$date, '+1 day', 'Y-m-d'],
            'week' => [$date->modify('monday this week'), '+1 week', 'Y-m-d'],
            'month' => [$first, '+1 month', 'Y-m'],
            'quarter' => [$first->modify("-$back months"), '+3 months', 'Y'],
            'year' => [$date->modify('first day of january this year'), '+1 year', 'Y'],
            default => throw new \InvalidArgumentException('Unknown report group'),
        };
        for ($count = 0; $count < Period::MAX_DAYS && $date <= $last; ++$count) {
            $key = $date->format($format);
            yield $group === 'quarter' ? $key . '-Q' . (intdiv((int) $date->format('n') - 1, 3) + 1) : $key;
            $date = $date->modify($step);
        }
    }
}
