<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\TriggerDescriberInterface;

/**
 * Says in plain words when a scheduled workflow runs: "Every Monday and Friday at 9:00 AM". Dates and times look like
 * everywhere else in the admin.
 */
class ScheduleDescriber implements TriggerDescriberInterface
{
    public function __construct(
        private readonly ScheduleStore $store,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getNextStart(string $triggerRef, array $websiteIds): ?\DateTimeImmutable
    {
        try {
            return Schedule::fromTriggerRef($triggerRef)
                ->getNext(new \DateTimeImmutable(), $this->store->getTimezone($websiteIds));
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @inheritDoc
     */
    public function describe(string $triggerRef): string
    {
        try {
            $schedule = Schedule::fromTriggerRef($triggerRef);
        } catch (\InvalidArgumentException $e) {
            return (string) __('On a schedule');
        }

        $cron = $schedule->getCronExpression();
        if ($cron !== null) {
            return $this->describeCron($cron);
        }
        $rules = array_values(array_unique(array_map([$this, 'describeRule'], $schedule->getRules())));
        $description = array_shift($rules);
        foreach ($rules as $rule) {
            $description = (string) __('%1, and %2', $description, lcfirst($rule));
        }

        return $schedule->getUntil() !== null
            ? (string) __('%1, until %2', $description, $this->formatDate($schedule->getUntil()))
            : $description;
    }

    /**
     * @param array<string, mixed> $rule normalized by Schedule
     */
    private function describeRule(array $rule): string
    {
        $interval = $rule['interval'];
        $at = isset($rule['at']) ? $this->formatTime($rule['at']) : '';
        if ($rule['every'] === Schedule::ONCE) {
            return (string) __('Once on %1 at %2', $this->formatDate($rule['date']), $at);
        }
        if ($rule['every'] === Schedule::HOUR) {
            $minute = sprintf('%02d', $rule['minute']);
            $text = $interval === 1
                ? __('Every hour at minute %1', $minute)
                : __('Every %1 hours at minute %2', $interval, $minute);
        } elseif ($rule['every'] === Schedule::DAY) {
            $text = $interval === 1
                ? __('Every day at %1', $at)
                : __('Every %1 days at %2', $interval, $at);
        } elseif ($rule['every'] === Schedule::WEEK) {
            $days = $this->describeDays($rule['days']);
            $weekdays = implode(',', $rule['days']);
            $text = match (true) {
                $interval > 1 => __('Every %1 weeks on %2 at %3', $interval, $days, $at),
                $weekdays === '1,2,3,4,5' => __('Every weekday at %1', $at),
                $weekdays === '1,2,3,4,5,6,7' => __('Every day at %1', $at),
                default => __('Every %1 at %2', $days, $at),
            };
        } else {
            $day = $rule['day_of_month'] > 28
                ? (string) __('%1 or the last day', $rule['day_of_month'])
                : $rule['day_of_month'];
            $text = $interval === 1
                ? __('Every month on day %1 at %2', $day, $at)
                : __('Every %1 months on day %2 at %3', $interval, $day, $at);
        }

        return $rule['date'] !== null ? (string) __('%1, from %2', $text, $this->formatDate($rule['date'])) : (string) $text;
    }

    /**
     * @param string $date 2026-12-24
     */
    private function formatDate(string $date): string
    {
        return $this->format($date, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::NONE);
    }

    /**
     * @param string $time 09:00
     */
    private function formatTime(string $time): string
    {
        return $this->format($time, \IntlDateFormatter::NONE, \IntlDateFormatter::SHORT);
    }

    private function format(string $value, int $dateType, int $timeType): string
    {
        $utc = new \DateTimeZone('UTC');

        return $this->timezone->formatDateTime(new \DateTime($value, $utc), $dateType, $timeType, null, 'UTC');
    }

    /**
     * @param int[] $days ISO weekdays
     */
    private function describeDays(array $days): string
    {
        $names = [
            1 => __('Monday'), __('Tuesday'), __('Wednesday'), __('Thursday'),
            __('Friday'), __('Saturday'), __('Sunday'),
        ];
        $selected = array_map(static fn (int $day): string => (string) $names[$day], $days);
        $last = array_pop($selected);

        return $selected === [] ? $last : (string) __('%1 and %2', implode(', ', $selected), $last);
    }

    /**
     * The common expressions read like a rule, everything else is quoted.
     */
    private function describeCron(string $cron): string
    {
        [$minute, $hour, $day, $month, $weekday] = preg_split('/\s+/', $cron) + array_fill(0, 5, '');
        $weekday = str_replace(['1-5', '1-7', '0-6'], ['1,2,3,4,5', '*', '*'], $weekday);
        $simple = $month === '*' && ctype_digit($minute) && ($hour === '*' || ctype_digit($hour));
        $rule = [
            'date' => null,
            'interval' => 1,
            'minute' => (int) $minute,
            'at' => sprintf('%02d:%02d', (int) $hour, (int) $minute),
        ];

        if ($day === '*' && $weekday === '*' && $simple) {
            return $this->describeRule($rule + ['every' => $hour === '*' ? Schedule::HOUR : Schedule::DAY]);
        }
        if ($day === '*' && $simple && $hour !== '*' && preg_match('/^[0-7](,[0-7])*$/', $weekday)) {
            $days = array_unique(array_map(static fn (string $d): int => (int) $d ?: 7, explode(',', $weekday)));
            sort($days);
            return $this->describeRule($rule + ['every' => Schedule::WEEK, 'days' => $days]);
        }
        if ($weekday === '*' && $simple && $hour !== '*' && ctype_digit($day) && (int) $day <= 28) {
            return $this->describeRule($rule + ['every' => Schedule::MONTH, 'day_of_month' => (int) $day]);
        }
        if (preg_match('/^\*(?:\/(\d+))? \* \* \* \*$/', $cron, $match)) {
            return (int) ($match[1] ?? 1) > 1
                ? (string) __('Every %1 minutes', $match[1])
                : (string) __('Every minute');
        }

        return (string) __('On the schedule "%1"', $cron);
    }
}
