<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use Cron\CronExpression;

/**
 * When a scheduled workflow runs: the value of its trigger_ref, which is a cron
 * expression or a list of rules (docs/05-triggers.md#scheduled-triggers).
 *
 * Rules are evaluated on the wall clock of the store. A day, week or month rule
 * gives one run per date even when the clocks change: a time that is skipped in
 * spring runs an hour later, a time that comes twice in autumn runs once.
 * "Every hour" means every real hour.
 */
class Schedule
{
    public const ONCE = 'once';
    public const HOUR = 'hour';
    public const DAY = 'day';
    public const WEEK = 'week';
    public const MONTH = 'month';

    private const MAX_RULES = 10;

    /** Longest interval: one year */
    private const MAX_INTERVAL = [self::HOUR => 24, self::DAY => 365, self::WEEK => 52, self::MONTH => 12];

    /** Timestamps in the database end in January 2038 */
    private const MAX_DATE = '2037-12-31';

    /** A Monday, so that "every 2 weeks" has a start even without a start date */
    private const ANCHOR = '1970-01-05';

    /**
     * @param array<int, array<string, mixed>> $rules normalized rules, empty for a cron expression
     */
    private function __construct(
        private readonly array $rules,
        private readonly ?string $until,
        private readonly ?CronExpression $cron
    ) {
    }

    /**
     * @throws \InvalidArgumentException with a message for the merchant
     */
    public static function fromTriggerRef(string $triggerRef): self
    {
        $triggerRef = trim($triggerRef);
        if (!str_starts_with($triggerRef, '{')) {
            try {
                return new self([], null, new CronExpression($triggerRef));
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException(
                    (string) __('"%1" is not a valid cron expression.', $triggerRef),
                    0,
                    $e
                );
            }
        }

        $data = json_decode($triggerRef, true);
        $rules = is_array($data) ? ($data['rules'] ?? null) : null;
        if (!is_array($rules) || $rules === []) {
            throw new \InvalidArgumentException((string) __('Choose when the workflow runs.'));
        }
        if (count($rules) > self::MAX_RULES) {
            throw new \InvalidArgumentException(
                (string) __('A workflow can have up to %1 schedules.', self::MAX_RULES)
            );
        }
        $until = $data['until'] ?? null;
        if ($until !== null && $until !== '' && !self::isDate($until)) {
            throw new \InvalidArgumentException((string) __('The end date is not a valid date.'));
        }

        return new self(
            array_map(static fn (mixed $rule): array => self::normalizeRule($rule), array_values($rules)),
            $until ?: null,
            null
        );
    }

    /**
     * The first run after the given moment, in the given time zone. Null when
     * the schedule is over.
     */
    public function getNext(\DateTimeInterface $after, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        $after = \DateTimeImmutable::createFromInterface($after)->setTimezone($timezone);
        if ($this->cron !== null) {
            return $this->nextOfCron($after, $timezone);
        }
        $next = null;
        foreach ($this->rules as $rule) {
            $candidate = match ($rule['every']) {
                self::ONCE => $this->nextOnce($rule, $after),
                self::HOUR => $this->nextHour($rule, $after),
                self::MONTH => $this->nextMonth($rule, $after),
                default => $this->nextDay($rule, $after),
            };
            if ($candidate !== null && ($next === null || $candidate < $next)) {
                $next = $candidate;
            }
        }

        return $next !== null && $this->until !== null && $next->format('Y-m-d') > $this->until ? null : $next;
    }

    /**
     * @return \DateTimeImmutable[]
     */
    public function getUpcoming(\DateTimeInterface $after, \DateTimeZone $timezone, int $count): array
    {
        $upcoming = [];
        while (count($upcoming) < $count && ($after = $this->getNext($after, $timezone)) !== null) {
            $upcoming[] = $after;
        }
        return $upcoming;
    }

    /**
     * @return array<int, array<string, mixed>> empty for a cron expression
     */
    public function getRules(): array
    {
        return $this->rules;
    }

    public function getUntil(): ?string
    {
        return $this->until;
    }

    public function getCronExpression(): ?string
    {
        return $this->cron?->getExpression();
    }

    /**
     * @return array{every: string, at: string, date: ?string, days: int[], day_of_month: int, minute: int, interval: int}
     */
    private static function normalizeRule(mixed $rule): array
    {
        $every = is_array($rule) ? ($rule['every'] ?? null) : null;
        if (!in_array($every, [self::ONCE, self::HOUR, self::DAY, self::WEEK, self::MONTH], true)) {
            throw new \InvalidArgumentException((string) __('Choose how often the workflow runs.'));
        }

        $date = ($rule['date'] ?? null) ?: null;
        if ($every === self::ONCE && $date === null) {
            throw new \InvalidArgumentException((string) __('Choose the date of the run.'));
        }
        if ($date !== null && !self::isDate($date)) {
            throw new \InvalidArgumentException((string) ($every === self::ONCE
                ? __('The date is not a valid date.')
                : __('The start date is not a valid date.')));
        }
        if ($date !== null && $date > self::MAX_DATE) {
            throw new \InvalidArgumentException((string) __('Choose a date before 2038.'));
        }

        $at = $rule['at'] ?? '';
        if ($every !== self::HOUR && (!is_string($at) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at))) {
            throw new \InvalidArgumentException((string) __('Choose a time between 00:00 and 23:59, for example 09:30.'));
        }

        // ISO weekdays, 1 = Monday. 0 is accepted as Sunday, as in cron.
        $days = array_map(
            static fn (int $day): int => $day === 0 ? 7 : $day,
            self::integers($rule['days'] ?? [], 0, 7, (string) __('The weekdays are not valid.'))
        );
        sort($days);
        if ($every === self::WEEK && $days === []) {
            throw new \InvalidArgumentException((string) __('Choose at least one weekday.'));
        }

        return [
            'every' => $every,
            'at' => is_string($at) ? $at : '',
            'date' => $date,
            'days' => array_values(array_unique($days)),
            'day_of_month' => self::integers(
                [$rule['day_of_month'] ?? 1],
                1,
                31,
                (string) __('Choose a day of the month between 1 and 31.')
            )[0],
            'minute' => self::integers(
                [$rule['minute'] ?? 0],
                0,
                59,
                (string) __('Choose a minute between 0 and 59.')
            )[0],
            'interval' => self::integers(
                [$rule['interval'] ?? 1],
                1,
                self::MAX_INTERVAL[$every] ?? PHP_INT_MAX,
                (string) __('The number of hours, days, weeks or months is not valid. The longest interval is one year.')
            )[0],
        ];
    }

    /**
     * @return int[]
     */
    private static function integers(mixed $values, int $min, int $max, string $error): array
    {
        $integers = [];
        foreach (is_array($values) ? $values : [null] as $value) {
            $value = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
            if ($value === false) {
                throw new \InvalidArgumentException($error);
            }
            $integers[] = $value;
        }
        return $integers;
    }

    private static function isDate(mixed $date): bool
    {
        return is_string($date)
            && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function nextOfCron(\DateTimeImmutable $after, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        $everyHour = $this->cron->getExpression(CronExpression::HOUR) === '*';
        try {
            do {
                $after = \DateTimeImmutable::createFromInterface(
                    $this->cron->getNextRunDate($after, 0, false, $timezone->getName())
                );
            } while (!$everyHour && $this->isRepeatedHour($after));
        } catch (\RuntimeException $e) {
            return null; // e.g. 31 February
        }
        return $after;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function nextOnce(array $rule, \DateTimeImmutable $after): ?\DateTimeImmutable
    {
        $run = $this->at($rule['date'], $rule['at'], $after);

        return $run > $after ? $run : null;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private function nextHour(array $rule, \DateTimeImmutable $after): \DateTimeImmutable
    {
        if ($rule['date'] !== null) {
            $start = $this->at($rule['date'], '00:00', $after);
            // One second earlier, so that midnight itself counts
            $after = max($after, $start->setTimestamp($start->getTimestamp() - 1));
        }
        $timestamp = $after->getTimestamp();
        $timestamp -= $timestamp % 60;
        do {
            // Aligned again in every round: some zones move their clocks by half an hour
            $wait = ($rule['minute'] - (int) $after->setTimestamp($timestamp)->format('i') + 60) % 60;
            $timestamp += ($wait === 0 ? 60 : $wait) * 60;
            $run = $after->setTimestamp($timestamp);
        } while ((int) $run->format('G') % $rule['interval'] !== 0
            || ($rule['interval'] > 1 && $this->isRepeatedHour($run)));

        return $run;
    }

    /**
     * @param array<string, mixed> $rule day or week rule
     */
    private function nextDay(array $rule, \DateTimeImmutable $after): \DateTimeImmutable
    {
        $weekly = $rule['every'] === self::WEEK;
        $anchor = $this->date($rule['date'] ?? self::ANCHOR);
        if ($weekly) {
            $anchor = $anchor->modify('monday this week');
        }
        $day = $this->date(max($after->format('Y-m-d'), $rule['date'] ?? ''));
        while (true) {
            $daysSince = intdiv($day->getTimestamp() - $anchor->getTimestamp(), 86400);
            $matches = $weekly
                ? intdiv($daysSince, 7) % $rule['interval'] === 0
                    && in_array((int) $day->format('N'), $rule['days'], true)
                : $daysSince % $rule['interval'] === 0;
            if ($matches && ($run = $this->at($day->format('Y-m-d'), $rule['at'], $after)) > $after) {
                return $run;
            }
            $day = $day->modify('+1 day');
        }
    }

    /**
     * Months without the chosen day run on their last day.
     *
     * @param array<string, mixed> $rule
     */
    private function nextMonth(array $rule, \DateTimeImmutable $after): \DateTimeImmutable
    {
        $anchor = $this->date($rule['date'] ?? self::ANCHOR);
        $month = $this->date(substr(max($after->format('Y-m-d'), $rule['date'] ?? ''), 0, 7) . '-01');
        while (true) {
            $monthsSince = ((int) $month->format('Y') - (int) $anchor->format('Y')) * 12
                + (int) $month->format('n') - (int) $anchor->format('n');
            $date = $month->format('Y-m-') . sprintf('%02d', min($rule['day_of_month'], (int) $month->format('t')));
            if ($monthsSince % $rule['interval'] === 0
                && $date >= (string) $rule['date']
                && ($run = $this->at($date, $rule['at'], $after)) > $after
            ) {
                return $run;
            }
            $month = $month->modify('+1 month');
        }
    }

    /**
     * Date and time on the wall clock of the store, the first one if it comes twice
     */
    private function at(string $date, string $time, \DateTimeImmutable $reference): \DateTimeImmutable
    {
        $run = new \DateTimeImmutable($date . ' ' . $time, $reference->getTimezone());

        return $this->isRepeatedHour($run) ? $run->setTimestamp($run->getTimestamp() - 3600) : $run;
    }

    /**
     * For counting days: in UTC every day has 24 hours
     */
    private function date(string $date): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }

    /**
     * Is this the second time the clock shows this hour today?
     */
    private function isRepeatedHour(\DateTimeImmutable $time): bool
    {
        return $time->setTimestamp($time->getTimestamp() - 3600)->format('H:i') === $time->format('H:i');
    }
}
