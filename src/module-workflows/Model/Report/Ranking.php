<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

use Magento\Framework\DB\Select;

/**
 * A bounded, deterministic top or bottom list. The implementations supply
 * metric names. User input can select a name, never a column expression.
 */
class Ranking
{
    public const MONEY_COLUMNS = [
        'revenue', 'after_refunds', 'paid', 'refunded', 'net_paid', 'average', 'subtotal',
        'total_sales', 'average_order_value', 'total_payments', 'net_payments', 'refunds',
    ];
    public const MAX_ROWS = 100;
    public const DEFAULT_ROWS = 10;

    /**
     * @param array<string, string> $groups
     * @param array<string, string> $metrics
     * @return list<array<string, mixed>>
     */
    public static function fields(array $groups, array $metrics): array
    {
        return [
            ['name' => 'group_by', 'label' => (string) __('One row per'), 'type' => 'select',
                'default' => array_key_first($groups), 'required' => true, 'options' => self::choices($groups)],
            ['name' => 'sort', 'label' => (string) __('Rank by'), 'type' => 'select',
                'default' => array_key_first($metrics), 'required' => true,
                'options' => self::choices($metrics + ['key' => (string) __('Group value')])],
            ['name' => 'direction', 'label' => (string) __('Start with'), 'type' => 'select',
                'default' => 'desc', 'required' => true, 'options' => self::choices([
                    'desc' => (string) __('Highest or newest'),
                    'asc' => (string) __('Lowest or oldest'),
                ])],
            ['name' => 'limit', 'label' => (string) __('Maximum rows'), 'type' => 'integer',
                'min' => 1, 'max' => self::MAX_ROWS, 'default' => self::DEFAULT_ROWS, 'required' => true,
                'help' => (string) __('The report ranks every group and returns up to %1 rows.', self::MAX_ROWS)],
        ];
    }

    /**
     * @param array<string, string> $values
     * @return list<array{value: string, label: string}>
     */
    private static function choices(array $values): array
    {
        $choices = [];
        foreach ($values as $value => $label) {
            $choices[] = ['value' => $value, 'label' => $label];
        }
        return $choices;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, string> $groups
     * @param array<string, string> $metrics
     * @return array<string, string>
     */
    public static function problems(array $config, array $groups, array $metrics): array
    {
        $errors = [];
        if (!in_array($config['group_by'] ?? array_key_first($groups), array_keys($groups), true)) {
            $errors['group_by'] = (string) __('Choose how to group this report.');
        }
        if (!in_array($config['sort'] ?? array_key_first($metrics), ['key', ...array_keys($metrics)], true)) {
            $errors['sort'] = (string) __('Choose a value to rank the rows by.');
        }
        if (!in_array($config['direction'] ?? 'desc', ['asc', 'desc'], true)) {
            $errors['direction'] = (string) __('Choose which rows come first.');
        }
        $limit = $config['limit'] ?? self::DEFAULT_ROWS;
        if ((!is_string($limit) && !is_int($limit)) || !preg_match('/^[1-9]\d{0,2}$/D', (string) $limit)
            || (int) $limit > self::MAX_ROWS
        ) {
            $errors['limit'] = (string) __('Choose between 1 and %1 rows.', self::MAX_ROWS);
        }
        return $errors;
    }

    /**
     * The grouped query supplies group_key and the metric aliases. Window
     * functions count the complete result before LIMIT without a second scan.
     *
     * @param array<string, mixed> $config
     * @param array<string, string> $metrics
     * @return list<array<string, mixed>>
     */
    public static function read(Select $groups, array $config, array $metrics, bool $checkRates = false): array
    {
        $connection = $groups->getConnection();
        $rank = $config['sort'] ?? array_key_first($metrics);
        $column = $rank === 'key' ? 'group_key' : $rank;
        if (!is_string($column) || ($column !== 'group_key' && !isset($metrics[$column]))) {
            throw new \InvalidArgumentException('Unknown report column');
        }
        // A time series needs all its dates before filling gaps, sorting and taking the requested page.
        // This is at most one grouped row per day, regardless of the number of source records.
        $series = ($config['time_series'] ?? false) === true
            && in_array($config['group_by'] ?? '', CalendarGroup::NAMES, true);
        $limit = max(1, min(self::MAX_ROWS, (int) ($config['limit'] ?? self::DEFAULT_ROWS)));
        $page = $config['result_page'] ?? null;
        if (!$series && $page instanceof GroupPage) {
            return $page->fetch($groups, $metrics, $column, ($config['direction'] ?? '') === 'asc', $limit, $checkRates);
        }
        $query = $connection->select()
            ->from(['report' => $groups])
            ->columns(['row_count' => new \Zend_Db_Expr('COUNT(*) OVER ()')])
            ->order('report.' . $column . (($config['direction'] ?? 'desc') === 'asc' ? ' ASC' : ' DESC'))
            ->limit($series ? Period::MAX_DAYS : $limit);
        if ($column !== 'group_key') {
            $query->order('report.group_key ASC');
        }
        if ($checkRates) {
            $query->columns(['invalid_rate' => new \Zend_Db_Expr('MAX(report.rate_missing) OVER ()')]);
        }
        return array_values($connection->fetchAll($query));
    }

    /**
     * Inspect volume or rate errors before dropping an empty page's metadata.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function visible(array $rows): array
    {
        return !empty($rows[0]['metadata_only']) ? [] : $rows;
    }

    /** @return array<string, string> */
    public static function outputs(): array
    {
        return [
            'items' => (string) __('Report rows'),
            'count' => (string) __('Rows returned'),
            'total' => (string) __('Total number of groups'),
            'has_more' => (string) __('More groups matched'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array{items: list<array<string, mixed>>, count: int, total: int, has_more: bool}
     */
    public static function output(array $items, int $total): array
    {
        return ['items' => $items, 'count' => count($items), 'total' => $total, 'has_more' => $total > count($items)];
    }
}
