<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

use MageOS\Workflows\Model\Search\SearchException;

/**
 * Calendar dates in the workflow website's timezone, shared with Get Sales Figures.
 */
class Period
{
    /** From a day last year through the same day this year, also with a February 29 in between */
    public const MAX_DAYS = 367;

    private const PERIOD_CUSTOM = 'custom';

    /** period => first and last day */
    private const PERIODS = [
        'today' => ['today', 'today'],
        'yesterday' => ['yesterday', 'yesterday'],
        'this_week' => ['monday this week', 'today'],
        'last_week' => ['monday last week', 'sunday last week'],
        'last_7_days' => ['-7 days', 'yesterday'],
        'previous_7_days' => ['-14 days', '-8 days'],
        'last_30_days' => ['-30 days', 'yesterday'],
        'previous_30_days' => ['-60 days', '-31 days'],
        'last_90_days' => ['-90 days', 'yesterday'],
        'this_month' => ['first day of this month', 'today'],
        'last_month' => ['first day of last month', 'last day of last month'],
        'this_year' => ['first day of january this year', 'today'],
        'last_year' => ['first day of january last year', 'last day of december last year'],
        'last_365_days' => ['-365 days', 'yesterday'],
    ];

    /** @return list<array<string, mixed>> */
    public static function fields(): array
    {
        $isCustom = ['period' => [self::PERIOD_CUSTOM]];
        return [
            ['name' => 'period', 'label' => (string) __('Period'), 'type' => 'select', 'required' => true,
                'default' => 'yesterday',
                'options' => [
                    ['value' => 'today', 'label' => (string) __('Today')],
                    ['value' => 'yesterday', 'label' => (string) __('Yesterday')],
                    ['value' => 'this_week', 'label' => (string) __('This week')],
                    ['value' => 'last_week', 'label' => (string) __('Last week')],
                    ['value' => 'last_7_days', 'label' => (string) __('Last 7 days, without today')],
                    ['value' => 'previous_7_days', 'label' => (string) __('The 7 days before the last 7 days')],
                    ['value' => 'last_30_days', 'label' => (string) __('Last 30 days, without today')],
                    ['value' => 'previous_30_days', 'label' => (string) __('The 30 days before the last 30 days')],
                    ['value' => 'last_90_days', 'label' => (string) __('Last 90 days, without today')],
                    ['value' => 'this_month', 'label' => (string) __('This month')],
                    ['value' => 'last_month', 'label' => (string) __('Last month')],
                    ['value' => 'this_year', 'label' => (string) __('This year')],
                    ['value' => 'last_year', 'label' => (string) __('Last year')],
                    ['value' => 'last_365_days', 'label' => (string) __('Last 365 days, without today')],
                    ['value' => self::PERIOD_CUSTOM, 'label' => (string) __('Other dates')],
                ]],
            ['name' => 'from', 'label' => (string) __('First Day'), 'type' => 'text', 'required' => true,
                'placeholder' => '2026-12-01', 'depends' => $isCustom],
            ['name' => 'to', 'label' => (string) __('Last Day'), 'type' => 'text', 'required' => true,
                'placeholder' => '2026-12-24', 'depends' => $isCustom],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: string, 1: string} first and last day
     */
    public static function days(array $config, \DateTimeZone $zone): array
    {
        $period = self::value($config, 'period') ?? 'yesterday';
        if ($period === self::PERIOD_CUSTOM) {
            $days = [self::value($config, 'from'), self::value($config, 'to')];
            if (in_array(null, $days, true)) {
                throw new SearchException((string) __('Enter the first and the last day.'));
            }
            if (preg_match('/^\d{4}-/', $days[0]) && preg_match('/^\d{4}-/', $days[1]) && $days[0] > $days[1]) {
                throw new SearchException((string) __('The first day is after the last day.'));
            }
            return $days;
        }
        return self::preset($period, new \DateTimeImmutable('today', $zone));
    }

    /** @return array{string, string} */
    public static function preset(string $period, \DateTimeImmutable $today): array
    {
        if (!isset(self::PERIODS[$period])) {
            throw new SearchException((string) __('Choose a period.'));
        }
        return array_map(
            static fn (string $day): string => $today->modify($day)->format('Y-m-d'),
            self::PERIODS[$period]
        );
    }

    /**
     * Grouped queries have a separate cost limit, including after resolving variables.
     *
     * @param array<string, mixed> $config
     * @return array<string, string>
     */
    public static function problems(array $config, bool $allowExpressions = true): array
    {
        $period = $config['period'] ?? 'yesterday';
        if ($period !== self::PERIOD_CUSTOM) {
            return is_string($period) && isset(self::PERIODS[$period]) ? [] : ['period' => (string) __('Choose a period.')];
        }
        $days = [];
        foreach (['from', 'to'] as $name) {
            $value = self::value($config, $name) ?? '';
            if ($allowExpressions && str_contains($value, '{{')) {
                continue;
            }
            if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $match)
                || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])
            ) {
                return [$name => (string) __('Enter a calendar date like 2026-12-24.')];
            }
            $days[$name] = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        }
        if (count($days) === 2) {
            if ($days['from'] > $days['to']) {
                return ['to' => (string) __('The first day is after the last day.')];
            }
            if ($days['from']->diff($days['to'])->days >= self::MAX_DAYS) {
                return ['to' => (string) __('Choose up to %1 days for a grouped report.', self::MAX_DAYS)];
            }
        }
        return [];
    }

    /**
     * Group the filtered UTC timestamps on local days, including offset changes.
     * The range filter itself stays on the indexed UTC column. Only internal
     * column names, integer offsets and UTC timestamps generated here enter SQL.
     */
    public static function localDate(string $column, string $from, string $to, \DateTimeZone $zone): string
    {
        $start = new \DateTimeImmutable($from, $zone);
        $end = (new \DateTimeImmutable($to, $zone))->modify('+1 day');
        $changes = $zone->getTransitions($start->getTimestamp(), $end->getTimestamp()) ?: [];
        $offset = $start->getOffset();
        if (count($changes) < 2) {
            return $offset === 0 ? "DATE($column)" : "DATE(TIMESTAMPADD(SECOND, $offset, $column))";
        }
        $cases = [];
        foreach (array_reverse(array_slice($changes, 1)) as $change) {
            $time = gmdate('Y-m-d H:i:s', $change['ts']);
            $cases[] = "WHEN $column >= '$time' THEN " . (int) $change['offset'];
        }
        $seconds = 'CASE ' . implode(' ', $cases) . " ELSE $offset END";
        return "DATE(TIMESTAMPADD(SECOND, $seconds, $column))";
    }

    /** @param array<string, mixed> $config */
    private static function value(array $config, string $name): ?string
    {
        $value = $config[$name] ?? null;
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
