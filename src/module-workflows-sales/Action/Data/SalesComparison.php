<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Action\Data;

use MageOS\Workflows\Model\Search\SearchException;

/**
 * Calendar days are counted before the search converts local midnight to UTC.
 * A daylight saving change must not make a week longer or shorter than seven days.
 */
class SalesComparison
{
    private const MODES = ['', 'none', 'previous_period', 'previous_month', 'previous_year', 'custom'];

    /**
     * @return list<array<string, mixed>>
     */
    public static function fields(): array
    {
        $whenCustom = ['comparison' => ['custom']];
        return [
            ['name' => 'comparison', 'label' => (string) __('Compare with'), 'type' => 'select',
                'default' => 'none', 'required' => false,
                'options' => [
                    ['value' => 'none', 'label' => (string) __('No comparison')],
                    ['value' => 'previous_period', 'label' => (string) __('Previous period of equal length')],
                    ['value' => 'previous_month', 'label' => (string) __('Previous full calendar month')],
                    ['value' => 'previous_year', 'label' => (string) __('Same dates last year')],
                    ['value' => 'custom', 'label' => (string) __('Other dates')],
                ],
                'help' => (string) __('Both periods use the same order filters and currency.')],
            ['name' => 'comparison_from', 'label' => (string) __('Compare from'), 'type' => 'text',
                'required' => true, 'placeholder' => '2025-12-01', 'depends' => $whenCustom],
            ['name' => 'comparison_to', 'label' => (string) __('Compare through'), 'type' => 'text',
                'required' => true, 'placeholder' => '2025-12-24', 'depends' => $whenCustom],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string>
     */
    public static function problems(array $config, bool $allowExpressions): array
    {
        $mode = $config['comparison'] ?? 'none';
        if (!in_array($mode, self::MODES, true)) {
            return ['comparison' => (string) __('Choose a comparison period.')];
        }
        if ($mode === '' || $mode === 'none') {
            return [];
        }
        $problems = [];
        if (($config['period'] ?? '') === 'custom') {
            $problems += self::checkDays($config, '', $allowExpressions);
        }
        if ($mode === 'custom') {
            $problems += self::checkDays($config, 'comparison_', $allowExpressions);
        }
        return $problems;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string>
     */
    private static function checkDays(array $config, string $prefix, bool $allowExpressions): array
    {
        $days = [];
        foreach (['from', 'to'] as $side) {
            $key = $prefix . $side;
            $value = $config[$key] ?? null;
            $value = is_string($value) ? trim($value) : '';
            if ($allowExpressions && str_contains($value, '{{')) {
                continue;
            }
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            ) {
                return [$key => (string) __('Enter a calendar date like 2026-12-24 to compare sales.')];
            }
            $days[$side] = $value;
        }
        if (isset($days['from'], $days['to']) && $days['from'] > $days['to']) {
            return [$prefix . 'to' => (string) __('The first day is after the last day.')];
        }
        return [];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{string,string}|null both days inclusive
     * @throws SearchException
     */
    public static function dates(array $config, string $from, string $to): ?array
    {
        $problems = self::problems($config, false);
        if ($problems !== []) {
            throw new SearchException(reset($problems));
        }
        $mode = $config['comparison'] ?? 'none';
        if ($mode === '' || $mode === 'none') {
            return null;
        }
        if ($mode === 'custom') {
            return [trim($config['comparison_from']), trim($config['comparison_to'])];
        }
        $utc = new \DateTimeZone('UTC');
        $first = new \DateTimeImmutable($from, $utc);
        $last = new \DateTimeImmutable($to, $utc);
        if ($mode === 'previous_month') {
            $start = $first->modify('first day of last month');
            return [$start->format('Y-m-d'), $start->format('Y-m-t')];
        }
        if ($mode === 'previous_year') {
            return [self::lastYear($first), self::lastYear($last)];
        }
        $days = $first->diff($last)->days + 1;
        return [$first->modify("-$days days")->format('Y-m-d'), $first->modify('-1 day')->format('Y-m-d')];
    }

    private static function lastYear(\DateTimeImmutable $day): string
    {
        // February 29 has no counterpart. Use the end of February, never March 1.
        return $day->format('m-d') === '02-29'
            ? $day->modify('-1 day -1 year')->format('Y-m-d')
            : $day->modify('-1 year')->format('Y-m-d');
    }
}
