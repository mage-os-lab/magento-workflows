<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

use MageOS\Workflows\Model\Search\SearchException;

/**
 * Translate an analytics question into the choices a published report can already run.
 * All names have to come from the report. Values go through the same condition builder.
 */
class ReportQuery
{
    /**
     * @param string[] $datasets
     * @param array<string, string> $groups
     * @param array<string, string> $metrics
     * @param array<string, string> $aliases extra metric names => existing metric
     * @param string[] $filters
     */
    public function __construct(
        private readonly array $datasets,
        private readonly array $groups,
        private readonly array $metrics,
        private readonly array $aliases = [],
        private readonly array $filters = [],
        private readonly bool $dated = true
    ) {
    }

    /**
     * Grouping and dates come from either the controls or the literal query.
     * The usual conditions below them remain in force in both modes.
     *
     * @param list<array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    public function form(array $fields): array
    {
        $mode = [
            'name' => 'report_mode', 'label' => (string) __('Build the report with'),
            'type' => 'select', 'default' => 'fields',
            'options' => [
                ['value' => 'fields', 'label' => (string) __('Report settings')],
                ['value' => 'query', 'label' => (string) __('Analytics query')],
            ],
        ];
        $example = 'FROM ' . $this->datasets[0] . ' SHOW ' . implode(', ', array_slice(array_keys($this->metrics), 0, 2))
            . ' GROUP BY ' . array_key_first($this->groups) . ($this->dated ? ' DURING last_7_days' : '') . ' LIMIT 10';
        $query = [
            'name' => 'query', 'label' => (string) __('Analytics query'), 'type' => 'textarea',
            'required' => true, 'depends' => ['report_mode' => ['query']], 'content' => 'literal',
            'placeholder' => $example,
            'analytics' => [
                'datasets' => $this->datasets,
                'measures' => $this->measures(),
                'aliases' => (object) $this->aliases,
                'groups' => array_keys($this->groups),
                'filters' => $this->filters,
                'dated' => $this->dated,
            ],
            'help' => (string) __('Use FROM %1. Choose measures with SHOW and one optional grouping with GROUP BY.',
                implode(' / ', $this->datasets)),
        ];
        foreach ($fields as $i => $field) {
            $fields[$i]['depends'] = ['report_mode' => ['fields']] + ($field['depends'] ?? []);
        }
        return [$mode, $query, ...$fields];
    }

    /**
     * @param array<string, mixed> $config
     */
    public function parse(array $config, \DateTimeImmutable $today): QueryPlan
    {
        $words = QueryWords::read($config['query'] ?? null);
        $words->expect('from');
        if (!in_array($words->next(), $this->datasets, true)) {
            throw new SearchException((string) __('Choose a source for this report. Use FROM %1.', implode(' / ', $this->datasets)));
        }
        $words->expect('show');
        $columns = [];
        do {
            $name = $words->next();
            $metric = $this->aliases[$name] ?? $name;
            if (!isset($this->metrics[$metric]) || isset($columns[$name])) {
                throw new SearchException((string) __('After SHOW, use each measure once. Choose from %1.', implode(', ', $this->measures())));
            }
            $columns[$name] = $metric;
        } while ($words->take(','));

        $conditions = $this->conditions($words, $config['conditions'] ?? '');
        $group = null;
        $series = $words->take('timeseries');
        if ($series || $words->take('group')) {
            if (!$series) {
                $words->expect('by');
            }
            $group = $words->next();
            if (!isset($this->groups[$group]) || ($series && !in_array($group, ['day', 'month'], true))) {
                throw new SearchException((string) __('Choose one grouping from %1.', implode(', ', array_keys($this->groups))));
            }
        }
        $tests = GroupPage::having($words, $columns);
        $dates = $this->dated ? QueryPeriod::read($words, $today) : [];
        if ($tests === [] && $this->dated) {
            $tests = GroupPage::having($words, $columns);
        }
        $sort = $series ? 'key' : reset($columns);
        $direction = $series ? 'asc' : 'desc';
        if ($words->take('order')) {
            $words->expect('by');
            $by = $words->next();
            $sort = $by === $group ? 'key' : ($columns[$by] ?? null);
            if ($sort === null) {
                throw new SearchException((string) __('Order by the grouping or by one of the measures listed in SHOW.'));
            }
            $direction = $words->take('desc') ? 'desc' : 'asc';
            if ($direction === 'asc') {
                $words->take('asc');
            }
        }
        $limited = $words->take('limit');
        $limit = $limited ? $words->next() : (string) Ranking::MAX_ROWS;
        if (!preg_match('/^[1-9]\d{0,2}$/D', $limit) || (int) $limit > Ranking::MAX_ROWS) {
            throw new SearchException((string) __('Use a LIMIT between 1 and %1.', Ranking::MAX_ROWS));
        }
        $page = GroupPage::read($words, $tests, $limited);
        if ($page && $group === null) {
            throw new SearchException((string) __('Choose GROUP BY or TIMESERIES to use HAVING or OFFSET.'));
        }
        $words->finish();

        return new QueryPlan($columns, $group, $dates + [
            'group_by' => $group ?? 'all',
            'time_series' => $series,
            'result_page' => $page,
            'sort' => $sort,
            'direction' => $direction,
            'limit' => (int) $limit,
            'conditions' => $conditions,
        ]);
    }

    /** @return string[] */
    public function measures(): array
    {
        return array_keys($this->metrics + $this->aliases);
    }

    private function conditions(QueryWords $words, mixed $existing): string
    {
        if (!is_string($existing)) {
            throw new SearchException((string) __('Check the conditions for the report.'));
        }
        if (!$words->take('where')) {
            return $existing;
        }
        if ($this->filters === []) {
            throw new SearchException((string) __('This report has no WHERE fields. Use the filters below the query.'));
        }
        $filters = [];
        do {
            $field = $words->next();
            $test = $words->next();
            $value = $words->next();
            if (count($filters) >= 5 || !in_array($field, $this->filters, true)) {
                throw new SearchException((string) __('Use up to five filters on %1, joined with AND.', implode(', ', $this->filters)));
            }
            if (!in_array($test, ['=', '!=', '<', '>', '<=', '>='], true)
                || !preg_match("/^(?:'[^']+'|-?\\d+(?:\\.\\d+)?)$/D", $value)
            ) {
                throw new SearchException((string) __('Compare a field with a number or text in single quotes.'));
            }
            $filters[] = [
                'attribute' => $field,
                'operator' => $test === '=' ? '==' : $test,
                'value' => trim($value, "'"),
            ];
        } while ($words->take('and'));

        if (!in_array(trim($existing), ['', '[]', '{}'], true)) {
            $tree = json_decode($existing, true, 32);
            if (!is_array($tree) || !is_array($tree['conditions'] ?? null)) {
                throw new SearchException((string) __('Check the conditions for the report.'));
            }
            $filters[] = $tree;
        }
        return json_encode(['aggregator' => 'all', 'conditions' => $filters], JSON_THROW_ON_ERROR);
    }
}
