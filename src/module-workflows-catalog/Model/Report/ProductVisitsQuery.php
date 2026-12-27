<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Report;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Report\Period;
use MageOS\Workflows\Model\Report\Ranking;
use MageOS\Workflows\Model\Search\SearchException;

/**
 * Only aggregated rows leave the database. A half-hour lookback distinguishes
 * visits already in progress, including those that cross local midnight.
 */
class ProductVisitsQuery
{
    private const MAX_VIEWS = 50000;
    private const PRODUCT_VIEW = 1;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly int $maxViews = self::MAX_VIEWS
    ) {
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, string> $metrics
     * @param int[] $websites
     * @return array<string, mixed>
     * @throws SearchException
     */
    public function read(array $config, array $metrics, array $websites, \DateTimeZone $zone): array
    {
        [$from, $to] = Period::days($config, $zone);
        $utc = new \DateTimeZone('UTC');
        $start = (new \DateTimeImmutable($from, $zone))->setTimezone($utc);
        $end = (new \DateTimeImmutable($to, $zone))->modify('+1 day')->setTimezone($utc);
        $group = (string) ($config['group_by'] ?? 'day');
        $limit = min(self::MAX_VIEWS, max(1, $this->maxViews));
        $input = $this->views($start, $end, $websites, (string) ($config['audience'] ?? 'all'), $limit);
        $connection = $input->getConnection();
        $activity = $connection->select()->from(['recorded' => $input])->columns([
            'volume' => new \Zend_Db_Expr('COUNT(*) OVER ()'),
            'prior_view' => new \Zend_Db_Expr(
                'LAG(logged_at) OVER (PARTITION BY store_id, subtype, subject_id ORDER BY logged_at, event_id)'
            ),
        ]);
        $day = Period::localDate('v.logged_at', $from, $to, $zone);
        $key = match ($group) {
            'all' => "'all'",
            'day' => $day,
            'month' => "LEFT($day, 7)",
            'store' => 'v.store_id',
            'audience' => 'v.subtype',
            default => throw new \InvalidArgumentException('Unknown report group'),
        };
        $first = '(v.prior_view IS NULL OR v.logged_at >= TIMESTAMPADD(MINUTE, 30, v.prior_view))';
        $groups = $connection->select()->from(['v' => $activity], [
            'group_key' => new \Zend_Db_Expr($key),
            'volume' => new \Zend_Db_Expr('MAX(v.volume)'),
            'visits' => new \Zend_Db_Expr("SUM(IF($first, 1, 0))"),
            'views' => new \Zend_Db_Expr('COUNT(*)'),
            'visitors' => new \Zend_Db_Expr('COUNT(DISTINCT v.subtype, v.subject_id)'),
            'viewed_products' => new \Zend_Db_Expr('COUNT(DISTINCT v.object_id)'),
            'guest_visits' => new \Zend_Db_Expr("SUM(IF(v.subtype = 1 AND $first, 1, 0))"),
            'customer_visits' => new \Zend_Db_Expr("SUM(IF(v.subtype = 0 AND $first, 1, 0))"),
        ])->group('group_key');
        // Keep the overflow marker even if the bounded input contains only lookback rows.
        $groups->where('v.logged_at >= ?', $start->format('Y-m-d H:i:s'))->orWhere('v.volume > ?', $limit);
        $rows = Ranking::read($groups, $config, $metrics);
        if ((int) ($rows[0]['volume'] ?? 0) > $limit) {
            throw new SearchException((string) __(
                'More than %1 product views match including the prior 30 minutes. Try a shorter period.',
                $limit
            ));
        }
        $names = $this->names($group);
        $items = [];
        foreach (Ranking::visible($rows) as $row) {
            $key = (string) $row['group_key'];
            $item = ['key' => $key, 'label' => $names[$key] ?? $key];
            foreach ($metrics as $metric => $label) {
                $item[$metric] = (int) $row[$metric];
            }
            $items[] = $item;
        }
        return Ranking::output($items, (int) ($rows[0]['row_count'] ?? 0)) + compact('from', 'to');
    }

    /** @param int[] $websites */
    private function views(
        \DateTimeImmutable $start,
        \DateTimeImmutable $end,
        array $websites,
        string $audience,
        int $limit
    ): Select {
        $select = $this->resource->getConnection()->select()
            ->from(['e' => $this->resource->getTableName('report_event')], [
                'event_id', 'logged_at', 'store_id', 'subject_id', 'subtype', 'object_id',
            ])
            ->joinInner(['s' => $this->resource->getTableName('store')], 's.store_id = e.store_id', [])
            ->where('e.event_type_id = ?', self::PRODUCT_VIEW)
            ->where('e.store_id > 0 AND e.subject_id > 0 AND e.object_id > 0')
            ->where('e.subtype IN (?)', match ($audience) {
                'guest' => [1],
                'customer' => [0],
                default => [0, 1],
            })
            ->where('e.logged_at >= ?', $start->modify('-30 minutes')->format('Y-m-d H:i:s'))
            ->where('e.logged_at < ?', $end->format('Y-m-d H:i:s'))
            ->limit($limit + 1);
        if ($websites !== []) {
            $select->where('s.website_id IN (?)', $websites);
        }
        return $select;
    }

    /** @return array<int|string, string> */
    private function names(string $group): array
    {
        if ($group === 'audience') {
            return ['0' => (string) __('Signed-in customers'), '1' => (string) __('Guests')];
        }
        $names = [];
        if ($group === 'store') {
            foreach ($this->stores->getStores() as $store) {
                $names[(int) $store->getId()] = (string) $store->getName();
            }
        }
        return $names;
    }
}
