<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Report;

use MageOS\Workflows\Model\Report\QueryPlan;
use MageOS\Workflows\Model\Report\ReportQuery;
use MageOS\Workflows\Model\Search\SearchException;
use PHPUnit\Framework\TestCase;

class ReportQueryTest extends TestCase
{
    private const GROUPS = ['day' => 'Day', 'month' => 'Month', 'status' => 'Order status'];
    private const MEASURES = ['orders' => 'Orders', 'customers' => 'Customers', 'after_refunds' => 'Net'];

    public function testTheWholePeriodIsOneRowWithOnlyTheChosenMeasures(): void
    {
        $plan = $this->parse("FROM sales\n  SHOW customers, total_sales\n  WHERE status = 'processing'\n  SINCE today");
        $filters = json_decode($plan->settings['conditions'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('status', $filters['conditions'][0]['attribute']);
        self::assertSame('processing', $filters['conditions'][0]['value']);
        self::assertSame('all', $plan->settings['group_by']);
        self::assertSame('2024-03-31', $plan->settings['from']);
        self::assertSame('2024-03-31', $plan->settings['to']);
        self::assertSame(['customers' => 'Customers', 'total_sales' => 'Net'], $plan->fields(self::GROUPS, self::MEASURES));
        $result = $plan->project(['items' => [['orders' => 6, 'after_refunds' => '10.91', 'customers' => 3]],
            'currency' => 'EUR', 'total' => 1]);
        self::assertSame([['customers' => 3, 'total_sales' => '10.91']], $result['items']);
        self::assertSame('EUR', $result['currency']);
        self::assertSame(1, $result['count']);
        self::assertFalse($result['has_more']);
    }

    public function testRenamedMeasuresControlOutputButKeepTheirUnderlyingTypesAndSortOrder(): void
    {
        $plan = $this->parse('FROM sales SHOW total_sales AS net_sales, orders AS Purchases TIMESERIES day '
            . 'HAVING purchases > 0 SINCE -1d ORDER BY net_sales DESC');
        self::assertSame('after_refunds', $plan->settings['sort']);
        self::assertSame(['net_sales'], $plan->moneyColumns());
        self::assertSame([
            'day' => 'Day', 'label' => 'Group name', 'net_sales' => 'Net sales (Net)', 'purchases' => 'Purchases (Orders)',
        ], $plan->fields(self::GROUPS, self::MEASURES));
        $result = $plan->project(['from' => '2024-03-30', 'to' => '2024-03-31', 'total' => 1,
            'items' => [['key' => '2024-03-30', 'label' => 'Sat', 'orders' => 6, 'after_refunds' => '19.02']]]);
        self::assertSame([['day' => '2024-03-30', 'label' => 'Sat', 'net_sales' => '19.02', 'purchases' => 6]],
            $result['items']);
    }

    public function testFiltersKeepCaseAndTheFormConditionsStayInPlace(): void
    {
        $plan = $this->parse("from SALES show orders WHERE status = 'In Review' AND store_id >= 3 "
            . "group by status during last_month order by orders DESC limit 4",
            '{"conditions":[{"attribute":"status","operator":"!=","value":"canceled"}]}'
        );
        $settings = $plan->settings;
        self::assertSame('last_month', $settings['period']);
        self::assertSame('status', $settings['group_by']);
        self::assertSame('orders', $settings['sort']);
        self::assertSame('desc', $settings['direction']);
        self::assertSame(4, $settings['limit']);
        $conditions = json_decode($settings['conditions'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('all', $conditions['aggregator']);
        self::assertSame('In Review', $conditions['conditions'][0]['value']);
        self::assertSame('>=', $conditions['conditions'][1]['operator']);
        self::assertSame('canceled', $conditions['conditions'][2]['conditions'][0]['value']);
        $result = $plan->project(['items' => [['label' => 'Pending', 'key' => 'pending', 'orders' => 6]], 'total' => 7]);
        self::assertSame([['status' => 'pending', 'label' => 'Pending', 'orders' => 6]], $result['items']);
        self::assertTrue($result['has_more']);
    }

    public function testDatesClampAtMonthEndsAndRespectCalendarBoundaries(): void
    {
        $settings = $this->parse('FROM sales SHOW orders TIMESERIES day SINCE -1m UNTIL yesterday')->settings;
        self::assertSame('2024-02-29', $settings['from']);
        self::assertSame('2024-03-30', $settings['to']);
        self::assertSame('key', $settings['sort']);
        self::assertSame('asc', $settings['direction']);
        $settings = $this->parse("FROM sales SHOW orders SINCE '2024-01-01' UNTIL 2024-12-31 LIMIT 100")->settings;
        self::assertSame(100, $settings['limit']);
        self::assertSame('2024-12-31', $settings['to']);
        self::assertSame('2024-03-24', $this->parse('FROM sales SHOW orders SINCE -7d')->settings['from']);
        self::assertSame('2024-03-17', $this->parse('FROM sales SHOW orders SINCE -2w')->settings['from']);
        self::assertSame('2023-03-31', $this->parse('FROM sales SHOW orders SINCE -1y UNTIL yesterday')->settings['from']);
    }

    public function testTimeSeriesFillGapsBeforeRankingAndCounting(): void
    {
        $plan = $this->parse('FROM sales SHOW total_sales WHERE store_id = 4 '
            . 'TIMESERIES day SINCE -3d ORDER BY total_sales DESC LIMIT 3');
        $report = $plan->project(['items' => [
            ['key' => '2024-03-30', 'label' => '2024-03-30', 'after_refunds' => '-1.10'],
            ['key' => '2024-03-31', 'label' => '2024-03-31', 'after_refunds' => '9.00'],
        ], 'total' => 2, 'from' => '2024-03-28', 'to' => '2024-03-31']);
        self::assertSame(['2024-03-31', '2024-03-28', '2024-03-29'], array_column($report['items'], 'day'));
        self::assertSame(['9.00', '0.00', '0.00'], array_column($report['items'], 'total_sales'));
        self::assertSame(4, $report['total']);
        self::assertTrue($report['has_more']);
        $plan = $this->parse('FROM sales SHOW orders TIMESERIES month SINCE -2m ORDER BY month DESC');
        $report = $plan->project(['items' => [], 'total' => 0, 'from' => '2024-01-31', 'to' => '2024-03-01']);
        self::assertSame(['2024-03', '2024-02', '2024-01'], array_column($report['items'], 'month'));
    }

    public function testTheCalendarFiltersIncludingMissingDaysBeforePaging(): void
    {
        $plan = $this->parse('FROM sales SHOW total_sales TIMESERIES day HAVING total_sales <= 0 '
            . 'SINCE -3d ORDER BY total_sales DESC LIMIT 2 OFFSET 1');
        $report = $plan->project(['items' => [
            ['key' => '2024-03-30', 'label' => '2024-03-30', 'after_refunds' => '-1.10'],
            ['key' => '2024-03-31', 'label' => '2024-03-31', 'after_refunds' => '9.00'],
        ], 'total' => 2, 'from' => '2024-03-28', 'to' => '2024-03-31']);
        self::assertSame(['2024-03-29', '2024-03-30'], array_column($report['items'], 'day'));
        self::assertSame(['0.00', '-1.10'], array_column($report['items'], 'total_sales'));
        self::assertSame(3, $report['total']);
        self::assertFalse($report['has_more']);
    }

    public function testUnknownOrIncompleteQueriesNeverRunWithDefaultSettings(): void
    {
        foreach ([
            'FROM sales SHOW orders GROUP BY day HAVING customers = 1 SINCE today',
            'FROM sales SHOW orders GROUP BY day HAVING orders = 1 OR orders < 5 SINCE today',
            'FROM sales SHOW orders GROUP BY day HAVING orders > 99999999999999999 SINCE today',
            "FROM sales SHOW orders GROUP BY day HAVING orders > 'status' SINCE today",
            'FROM sales SHOW orders GROUP BY day HAVING orders = 1 AND orders > 2 AND orders > 3 '
                . 'AND orders > 4 AND orders > 5 AND orders > 6 SINCE today',
            'FROM sales SHOW orders HAVING orders != 0 SINCE today',
            'FROM sales SHOW orders GROUP BY day SINCE today LIMIT 2 OFFSET 10001',
            'FROM sales SHOW orders TIMESERIES day SINCE today OFFSET 1',
            null, ['orders'], '', str_repeat(' ', 2001), 'FROM inventory SHOW orders SINCE today',
            'FROM sales SHOW orders AS purchases, customers AS PURCHASES SINCE today',
            'FROM sales SHOW orders AS first_count, orders AS second_count SINCE today',
            'FROM sales SHOW orders AS purchases SINCE today ORDER BY orders',
            'FROM sales SHOW orders AS purchases GROUP BY day HAVING orders > 0 SINCE today',
            'FROM sales SHOW orders AS ' . str_repeat('a', 49) . ' SINCE today',
            'FROM sales SHOW orders AS __proto__ SINCE today',
            'FROM sales SHOW orders AS prototype SINCE today',
            'FROM sales SHOW orders AS constructor SINCE today',
            'FROM sales SHOW orders AS entity_id SINCE today',
            'FROM sales SHOW orders AS label SINCE today',
            'FROM sales SHOW orders AS day SINCE today',
            'FROM sales SHOW orders AS total_sales SINCE today',
            'FROM sales SHOW orders AS customers SINCE today',
            'FROM sales SHOW orders AS 99 SINCE today',
            'FROM sales SHOW orders AS check.name SINCE today',
            'FROM sales SHOW orders SINCE -53w',
            'FROM sales SHOW orders SINCE -2y',
            'FROM sales SHOW orders, orders SINCE today', 'FROM sales SHOW missing SINCE today',
            'FROM sales SHOW orders WHERE other = 1 SINCE today', 'FROM sales SHOW orders WHERE status = Open SINCE today',
            'FROM sales SHOW orders GROUP BY field SINCE today', 'FROM sales SHOW orders TIMESERIES status DURING today',
            'FROM sales SHOW orders SINCE 2024-01-01 UNTIL 2025-01-01', 'FROM sales SHOW orders DURING custom',
            'FROM sales SHOW orders SINCE today UNTIL yesterday', 'FROM sales SHOW orders SINCE 2024-02-30',
            'FROM sales SHOW orders SINCE today ORDER BY customers', 'FROM sales SHOW orders LIMIT 2',
            'FROM sales SHOW orders SINCE today LIMIT 0', 'FROM sales SHOW orders SINCE today LIMIT 101',
            'FROM sales SHOW orders SINCE today ORDER BY orders DESC ASC', 'FROM sales SHOW orders SINCE today trailing',
            'FROM sales SHOW orders SINCE {{ trigger.created_at }}', 'FROM sales SHOW orders SINCE today,',
        ] as $text) {
            try {
                $this->parse($text);
                self::fail('Expected an invalid query');
            } catch (SearchException $e) {
                self::assertTrue($e->getMessage() !== '');
            }
        }
    }

    private function parse(mixed $query, string $conditions = ''): QueryPlan
    {
        $parser = new ReportQuery(['sales'], self::GROUPS, self::MEASURES, ['total_sales' => 'after_refunds'], ['status', 'store_id']);
        return $parser->parse(compact('query', 'conditions'), new \DateTimeImmutable('2024-03-31', new \DateTimeZone('Europe/Berlin')));
    }
}
