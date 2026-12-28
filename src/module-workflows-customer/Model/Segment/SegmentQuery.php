<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Model\Segment;

use Magento\Customer\Model\Config\Share;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\WorkflowsCustomer\Model\BirthdayCalculator;

/**
 * One definition for a count, a single account and membership changes.
 * All choices of table, field and comparison come from the module.
 */
class SegmentQuery
{
    private const COUNT_LIMIT = 10000;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly SegmentCatalog $catalog,
        private readonly Share $share,
        private readonly RecordSearch $search,
        private readonly BirthdayCalculator $birthdays
    ) {
    }

    /**
     * @return array{count: int, more: bool}
     */
    public function preview(Segment $segment): array
    {
        $db = $this->resource->getConnection();
        $ids = $this->select($segment)->limit(self::COUNT_LIMIT + 1);
        $count = (int) $db->fetchOne($db->select()->from(['matching' => $ids], [new Expression('COUNT(*)')]));
        return ['count' => min(self::COUNT_LIMIT, $count), 'more' => $count > self::COUNT_LIMIT];
    }

    public function contains(Segment $segment, int $customerId): bool
    {
        return $customerId > 0 && (bool) $this->resource->getConnection()->fetchOne(
            $this->select($segment, $customerId)
        );
    }

    public function select(Segment $segment, ?int $customerId = null, ?\DateTimeImmutable $at = null): Select
    {
        $website = $this->catalog->websiteFor($segment);
        $db = $this->resource->getConnection();
        $query = $db->select()->from(['main' => $this->resource->getTableName('customer_entity')], ['entity_id']);
        if ($this->share->isWebsiteScope()) {
            $query->where('main.website_id = ?', $segment->websiteId);
        }
        if ($customerId !== null) {
            $query->where('main.entity_id = ?', $customerId);
        }
        if ($segment->uses('country')) {
            $query->joinLeft(
                ['billing' => $this->resource->getTableName('customer_address_entity')],
                'main.default_billing = billing.entity_id AND billing.parent_id = main.entity_id',
                []
            );
        }
        if ($segment->uses('spent', 'orders', 'last_order')) {
            $totals = $this->totals($segment, $website->getStoreIds(), $customerId);
            $query->joinLeft(['purchases' => $totals], 'purchases.customer_id = main.entity_id', []);
        }
        $zone = $this->search->getTimezone([$segment->websiteId]);
        $today = ($at ?? new \DateTimeImmutable())->setTimezone($zone)->setTime(0, 0);
        $conditions = [];
        foreach ($segment->rules as $rule) {
            $conditions[] = $this->condition($rule['field'], $rule['operator'], $rule['value'], $today);
        }
        $query->where(implode($segment->match === 'any' ? ' OR ' : ' AND ', $conditions), null, Select::TYPE_CONDITION);
        return $query;
    }

    /**
     * Restrict the aggregate too. Checking one order should only read its customer's orders.
     *
     * @param array<int, int|string> $stores
     */
    private function totals(Segment $segment, array $stores, ?int $customerId): Select
    {
        $db = $this->resource->getConnection();
        $fields = ['customer_id'];
        if ($segment->uses('orders')) {
            $fields['orders_count'] = new Expression('COUNT(*)');
        }
        if ($segment->uses('spent')) {
            $currency = $db->quote($segment->currency);
            $fields['spent'] = new Expression(
                "SUM(CASE WHEN base_currency_code = $currency THEN "
                . 'COALESCE(base_total_paid, 0) - COALESCE(base_total_refunded, 0) ELSE 0 END)'
            );
        }
        if ($segment->uses('last_order')) {
            $fields['last_order'] = new Expression('MAX(created_at)');
        }
        $totals = $db->select()->from($this->resource->getTableName('sales_order'), $fields)
            ->where('store_id IN (?)', array_map('intval', $stores))
            ->where('customer_id IS NOT NULL')->where("state <> 'canceled'")
            ->where('customer_is_guest = 0 OR customer_is_guest IS NULL')
            ->group('customer_id');
        if ($customerId !== null) {
            $totals->where('customer_id = ?', $customerId);
        }
        return $totals;
    }

    private function condition(string $field, string $operator, string $value, \DateTimeImmutable $today): string
    {
        $db = $this->resource->getConnection();
        if ($field === 'birthday') {
            return $db->quoteInto("DATE_FORMAT(main.dob, '%m-%d') IN (?)", $this->birthdays->anniversaryMonthDaysFor($today));
        }
        if ($field === 'registered' || $field === 'last_order') {
            $column = $field === 'registered' ? 'main.created_at' : 'purchases.last_order';
            if ($operator === 'never') {
                return $column . ' IS NULL';
            }
            $start = $today->modify('-' . ((int) $value - 1) . ' days');
            $utc = new \DateTimeZone('UTC');
            $from = $db->quote($start->setTimezone($utc)->format('Y-m-d H:i:s'));
            $until = $db->quote($today->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'));
            return $operator === 'before' ? "$column < $from" : "($column >= $from AND $column < $until)";
        }
        $column = match ($field) {
            'orders' => 'COALESCE(purchases.orders_count, 0)',
            'spent' => 'COALESCE(purchases.spent, 0)',
            'group' => 'main.group_id',
            'country' => 'billing.country_id',
            default => throw new \InvalidArgumentException('Unknown segment field ' . $field),
        };
        $comparison = match ($operator) {
            'gte' => '>=',
            'lte' => '<=',
            'eq' => '=',
            default => throw new \InvalidArgumentException('Unknown segment operator ' . $operator),
        };
        return $column . ' ' . $comparison . ' ' . $db->quote($value);
    }
}
