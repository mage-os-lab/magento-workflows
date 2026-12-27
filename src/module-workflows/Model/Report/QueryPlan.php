<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

/** A checked query, its native report options and the exact columns exposed to later steps. */
class QueryPlan
{
    /**
     * @param array<string, string> $columns selected name => metric
     * @param array<string, mixed> $settings
     * @param list<string> $renamed
     */
    public function __construct(
        private readonly array $columns,
        private readonly ?string $dimension,
        public readonly array $settings,
        private readonly array $renamed = []
    ) {
    }

    /**
     * @param array<string, string> $groups
     * @param array<string, string> $metrics
     * @return array<string, string>
     */
    public function fields(array $groups, array $metrics): array
    {
        $fields = $this->dimension === null ? [] : [
            $this->dimension => $groups[$this->dimension],
            'label' => (string) __('Group name'),
        ];
        foreach ($this->columns as $name => $metric) {
            $fields[$name] = in_array($name, $this->renamed, true)
                ? ucfirst(str_replace('_', ' ', $name)) . ' (' . $metrics[$metric] . ')'
                : $metrics[$metric];
        }
        return $fields;
    }

    /** @return list<string> Output names for measures that need currency formatting. */
    public function moneyColumns(): array
    {
        return array_keys(array_intersect($this->columns, Ranking::MONEY_COLUMNS));
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public function project(array $report): array
    {
        if ($this->settings['time_series'] ?? false) {
            $report = $this->fillDates($report);
        }
        $rows = [];
        foreach ($report['items'] as $item) {
            $row = $this->dimension === null ? [] : [
                $this->dimension => $item['key'],
                'label' => $item['label'],
            ];
            foreach ($this->columns as $name => $metric) {
                $row[$name] = $item[$metric];
            }
            $rows[] = $row;
        }
        if ($this->dimension === null && $rows === []) {
            $rows[] = array_map($this->zero(...), $this->columns);
        }
        $output = Ranking::output($rows, $this->dimension === null ? 1 : (int) $report['total']) + $report;
        $output['has_more'] = ($this->settings['result_page']->offset ?? 0) + count($rows) < $output['total'];
        return $output;
    }

    private function zero(string $metric): int|string
    {
        return in_array($metric, Ranking::MONEY_COLUMNS, true) ? '0.00' : 0;
    }

    /**
     * Fill at most one year of aggregate rows in memory. All source filtering,
     * rate checks and input volume checks have already happened in the report.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function fillDates(array $report): array
    {
        $byDate = array_column($report['items'], null, 'key');
        $month = $this->dimension === 'month';
        $zone = new \DateTimeZone('UTC');
        $date = new \DateTimeImmutable($report['from'], $zone);
        $last = new \DateTimeImmutable($report['to'], $zone);
        if ($month) {
            $date = $date->modify('first day of this month');
        }
        $empty = [];
        foreach ($this->columns as $metric) {
            $empty[$metric] = $this->zero($metric);
        }
        $dates = [];
        while ($date <= $last && count($dates) < 366) {
            $code = $date->format($month ? 'Y-m' : 'Y-m-d');
            $dates[] = $byDate[$code] ?? (['key' => $code, 'label' => $code] + $empty);
            $date = $date->modify($month ? '+1 month' : '+1 day');
        }
        $page = $this->settings['result_page'] ?? null;
        if ($page instanceof GroupPage) {
            $dates = array_values(array_filter($dates, $page->includes(...)));
        }
        $sort = $this->settings['sort'];
        $direction = $this->settings['direction'] === 'desc' ? -1 : 1;
        if ($sort === 'key') {
            if ($direction === -1) {
                $dates = array_reverse($dates);
            }
        } else {
            // Stable ties keep the earlier date first, just like Ranking.
            usort($dates, static fn (array $a, array $b): int =>
                $direction * bccomp((string) $a[$sort], (string) $b[$sort], 10));
        }
        return Ranking::output(array_slice($dates, $page->offset ?? 0, $this->settings['limit']), count($dates)) + $report;
    }
}
