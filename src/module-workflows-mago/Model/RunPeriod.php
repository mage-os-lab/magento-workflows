<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

/**
 * Calendar periods in the store's time zone. Database timestamps are in UTC.
 */
class RunPeriod
{
    public const OPTIONS = [
        'today', 'yesterday', 'this_week', 'last_week', 'last_7_days',
        'this_month', 'last_month', 'last_30_days',
    ];

    /**
     * The end is exclusive, including on days with 23 or 25 hours.
     *
     * @param string $period
     * @param \DateTimeImmutable $now
     * @return array{from:string, before:string, label:string}
     */
    public static function bounds(string $period, \DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0);
        $tomorrow = $today->modify('+1 day');
        [$from, $before] = match ($period) {
            'today' => [$today, $tomorrow],
            'yesterday' => [$today->modify('-1 day'), $today],
            'this_week' => [$today->modify('monday this week'), $tomorrow],
            'last_week' => [$today->modify('monday last week'), $today->modify('monday this week')],
            'last_7_days' => [$today->modify('-6 days'), $tomorrow],
            'this_month' => [$today->modify('first day of this month'), $tomorrow],
            'last_month' => [$today->modify('first day of last month'), $today->modify('first day of this month')],
            'last_30_days' => [$today->modify('-29 days'), $tomorrow],
            default => throw new \InvalidArgumentException('Unknown run period.'),
        };

        $utc = new \DateTimeZone('UTC');
        $lastDay = $before->modify('-1 day');
        return [
            'from' => $from->setTimezone($utc)->format('Y-m-d H:i:s'),
            'before' => $before->setTimezone($utc)->format('Y-m-d H:i:s'),
            'label' => $from->format('Y-m-d')
                . ($from == $lastDay ? '' : ' to ' . $lastDay->format('Y-m-d'))
                . ' (' . $now->getTimezone()->getName() . ')',
        ];
    }
}
