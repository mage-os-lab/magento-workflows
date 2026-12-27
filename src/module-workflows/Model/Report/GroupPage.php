<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Report;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Search\SearchException;

/**
 * Filter aggregated measures, then take a page. The only paths to an
 * instance are the bounded query grammar and the report's own measures.
 */
class GroupPage
{
    /** @param list<array{string, string, string}> $tests */
    private function __construct(private readonly array $tests, public readonly int $offset)
    {
    }

    /**
     * @param array<string, string> $columns selected name => internal measure
     * @return list<array{string, string, string}>
     */
    public static function having(QueryWords $words, array $columns): array
    {
        if (!$words->take('having')) {
            return [];
        }
        $tests = [];
        do {
            $metric = $columns[$words->next()] ?? null;
            $operator = $words->next();
            $number = $words->next();
            if ($metric === null || count($tests) >= 5
                || !in_array($operator, ['=', '!=', '>', '>=', '<', '<='], true)
                || !preg_match('/\A-?\d{1,16}(?:\.\d{1,10})?\z/', $number)
            ) {
                throw new SearchException((string) __(
                    'Use HAVING to compare up to five measures from SHOW with numbers, joined with AND.'
                ));
            }
            $tests[] = [$metric, $operator, $number];
        } while ($words->take('and'));
        return $tests;
    }

    /**
     * @param list<array{string, string, string}> $tests
     */
    public static function read(QueryWords $words, array $tests, bool $limited): ?self
    {
        $skip = $limited && $words->take('offset') ? $words->next() : '0';
        if (!preg_match('/\A(?:0|[1-9]\d{0,4})\z/', $skip) || (int) $skip > 10000) {
            throw new SearchException((string) __('Choose an OFFSET between 0 and 10,000 after LIMIT.'));
        }
        return $tests === [] && $skip === '0' ? null : new self($tests, (int) $skip);
    }

    /**
     * For the calendar, apply the same tests after adding empty days.
     *
     * @param array<string, mixed> $row
     */
    public function includes(array $row): bool
    {
        foreach ($this->tests as [$field, $operator, $number]) {
            $order = bccomp((string) ($row[$field] ?? 0), $number, 10);
            if (!match ($operator) {
                '=' => $order === 0,
                '!=' => $order !== 0,
                '>' => $order > 0,
                '>=' => $order >= 0,
                '<' => $order < 0,
                '<=' => $order <= 0,
                default => false,
            }) {
                return false;
            }
        }
        return true;
    }

    /**
     * Rank matching groups first. Even an empty page needs the overall
     * count, exchange-rate warning and volume check from the same scan.
     * Return one metadata row for that case and discard it before projection.
     *
     * @param array<string, string> $metrics
     * @return list<array<string, mixed>>
     */
    public function fetch(
        Select $groups,
        array $metrics,
        string $column,
        bool $ascending,
        int $limit,
        bool $checkRates
    ): array {
        $db = $groups->getConnection();
        $terms = [];
        foreach ($this->tests as [$name, $operator, $number]) {
            if (!isset($metrics[$name]) || !in_array($operator, ['=', '!=', '>', '>=', '<', '<='], true)) {
                throw new \InvalidArgumentException('Unknown group comparison');
            }
            $field = $db->quoteIdentifier('report.' . $name);
            $scale = in_array($name, Ranking::MONEY_COLUMNS, true) ? 2 : 4;
            $terms[] = $db->quoteInto("ROUND(COALESCE($field, 0), $scale) $operator CAST(? AS DECIMAL(26,10))", $number);
        }
        $order = $db->quoteIdentifier('report.' . $column) . ($ascending ? ' ASC' : ' DESC');
        if ($column !== 'group_key') {
            $order .= ', report.group_key ASC';
        }
        // Without HAVING all groups match. MySQL rejects an ordinal like 1 in a window's ORDER BY.
        $count = 'COUNT(*)';
        if ($terms) {
            $matches = 'IF(' . implode(' AND ', $terms) . ', 1, 0)';
            $count = "SUM($matches)";
            $order = "$matches DESC, $order";
        }
        $ranked = $db->select()->from(['report' => $groups])->columns([
            'row_count' => new \Zend_Db_Expr("$count OVER ()"),
            'page_row' => new \Zend_Db_Expr("ROW_NUMBER() OVER (ORDER BY $order)"),
        ]);
        if ($checkRates) {
            $ranked->columns(['invalid_rate' => new \Zend_Db_Expr('MAX(report.rate_missing) OVER ()')]);
        }
        $result = $db->select()->from(['ranked' => $ranked])
            ->where('page_row > ?', $this->offset)
            ->where('page_row <= ?', $this->offset + $limit)
            ->where('page_row <= row_count')
            ->orWhere('page_row = 1 AND row_count <= ?', $this->offset)
            ->order('page_row ASC')->limit($limit);
        $rows = array_values($db->fetchAll($result));
        if ($rows && (int) $rows[0]['row_count'] <= $this->offset) {
            $rows[0]['metadata_only'] = true;
        }
        return $rows;
    }
}
