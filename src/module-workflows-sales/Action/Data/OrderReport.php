<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Data;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\GroupedReport;
use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Report\Period;
use MageOS\Workflows\Model\Report\Ranking;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchException;
use MageOS\WorkflowsSales\Model\Search\OrderSource;
use MageOS\WorkflowsSales\Model\Search\SalesOptions;

/**
 * Filter in the same scope as Get Orders. Reduce the selection to distinct
 * order IDs before joining any lines, even for filters on payment records.
 */
abstract class OrderReport extends GroupedReport
{
    protected const QUERY_FILTERS = [
        'state', 'status', 'store_id', 'customer_group_id', 'shipping_country', 'payment_method', 'base_grand_total',
    ];

    public function __construct(
        private readonly RecordSearch $search,
        private readonly OrderSource $orders,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Decimal $decimal,
        private readonly ResourceConnection $resource,
        private readonly StoreManagerInterface $stores,
        private readonly SalesOptions $options
    ) {
    }

    public function getAclResource(): ?string
    {
        return $this->orders->getAclResource();
    }

    protected function mayRead(): bool
    {
        return $this->search->isAllowed($this->orders);
    }

    public function getConfigForm(): array
    {
        return [
            ...$this->reportFields(Period::fields()),
            ['name' => 'conditions', 'label' => (string) __('Only Orders That Match'), 'type' => 'conditions',
                'entity' => 'data.find_orders', 'required' => false,
                'help' => (string) __('Canceled orders never count. Refunds count against the original order date.')],
        ];
    }

    public function getOutputFields(): array
    {
        return parent::getOutputFields() + [
            'from' => (string) __('First Day'),
            'to' => (string) __('Last Day'),
            'currency' => (string) __('Currency'),
        ];
    }

    public function getRecordFields(): array
    {
        return parent::getRecordFields() + ['currency' => (string) __('Currency')];
    }

    public function findConfigProblems(array $config): array
    {
        return parent::findConfigProblems($config) + ($this->usesQuery($config) ? [] : Period::problems($config));
    }

    protected function queryFilterProblem(string $conditions): ?string
    {
        return $this->search->getProblem($this->orders, $conditions);
    }

    protected function report(ExecutionContextInterface $ctx, array $config): array
    {
        $websites = $this->search->websitesFor($ctx);
        $zone = $this->search->getTimezone($websites);
        return $this->selectColumns(
            $config,
            $zone,
            fn (array $settings): array => $this->read($settings, $websites, $zone)
        );
    }

    /**
     * @param array<string, mixed> $config
     * @param int[] $websites
     * @return array<string, mixed>
     */
    private function read(array $config, array $websites, \DateTimeZone $zone): array
    {
        $problems = Period::problems($config, false);
        if ($problems !== []) {
            throw new SearchException(reset($problems));
        }
        [$from, $to] = Period::days($config, $zone);
        $group = (string) ($config['group_by'] ?? array_key_first($this->groups()));
        $currency = (string) $this->scopeConfig->getValue(Currency::XML_PATH_CURRENCY_BASE);
        $orders = $this->selection($websites, $from, $to, $group, (string) ($config['conditions'] ?? ''));
        $connection = $orders->getConnection();
        $code = $connection->quote($currency);
        $rate = "IF(main.base_currency_code = $code, 1, main.base_to_global_rate)";
        $missing = "COALESCE(main.base_currency_code, '') <> $code AND ("
            . "COALESCE(main.global_currency_code, '') <> $code OR COALESCE(main.base_to_global_rate, 0) <= 0)";
        $grouped = $orders->columns(['rate_missing' => new \Zend_Db_Expr("MAX(IF($missing, 1, 0))")]);
        $day = Period::localDate('main.created_at', $from, $to, $zone);
        $columns = $this->aggregate($grouped, $group, $day, $rate);
        $grouped->columns(array_map(static fn (string $sql) => new \Zend_Db_Expr($sql), $columns))
            ->group('group_key');
        $metrics = $this->metrics();
        $rows = Ranking::read($grouped, $config, $metrics, true);
        if (!empty($rows[0]['invalid_rate'])) {
            throw new SearchException((string) __(
                'Some orders have no exchange rate to %1. Narrow the date range or filter by store view.',
                $currency
            ));
        }

        $names = $rows === [] ? [] : $this->names($group);
        $items = [];
        foreach (Ranking::visible($rows) as $row) {
            $key = (string) $row['group_key'];
            $item = ['key' => $key, 'label' => (string) ($names[$key] ?? ($key === '' ? __('Unknown') : $key))];
            foreach ($metrics as $name => $label) {
                $value = (string) ($row[$name] ?? '0');
                $item[$name] = match ($name) {
                    'orders', 'customers' => (int) $value,
                    'quantity', 'shipped', 'returned', 'canceled' => $this->decimal->round($value, 4),
                    default => $this->decimal->format($value, 2),
                };
            }
            $items[] = $item + ['currency' => $currency];
        }
        return Ranking::output($items, (int) ($rows[0]['row_count'] ?? 0)) + compact('from', 'to', 'currency');
    }

    /**
     * @param int[] $websites
     * @throws SearchException
     */
    private function selection(array $websites, string $from, string $to, string $group, string $conditions): Select
    {
        $tree = ['conditions' => [
            ['attribute' => 'created_at', 'operator' => '>=', 'value' => $from],
            ['attribute' => 'created_at', 'operator' => '<=', 'value' => $to],
            ['attribute' => 'state', 'operator' => '!=', 'value' => Order::STATE_CANCELED],
        ]];
        if (!in_array(trim($conditions), ['', '[]', '{}'], true)) {
            $filters = json_decode($conditions, true);
            if (!is_array($filters) || !is_array($filters['conditions'] ?? null)) {
                throw new SearchException((string) __('Check the conditions for the report.'));
            }
            $tree['conditions'][] = $filters;
        }
        $related = in_array($group, ['payment_method', 'shipping_country'], true);
        $select = $this->search->createSelect(
            $this->orders,
            json_encode($tree, JSON_THROW_ON_ERROR),
            $websites,
            $related ? [$this->orders->getFields()[$group]] : []
        );
        // A direct aggregation keeps the common day, store and product reports
        // on the indexed order scan. A payment join can repeat an order.
        if (!$related && !isset($select->getPart(Select::FROM)['payment'])) {
            return $select;
        }
        $select->columns(['order_id' => 'main.entity_id'])->group('main.entity_id');
        if ($related) {
            $dimension = $group === 'payment_method' ? 'payment.method' : 'shipping.country_id';
            $select->columns([
                'dimension' => new \Zend_Db_Expr(
                    "IF(COUNT(DISTINCT $dimension) > 1, '__multiple__', COALESCE(MIN($dimension), ''))"
                ),
            ]);
        }
        return $select->getConnection()->select()
            ->from(['picked' => $select], [])
            ->joinInner(['main' => $this->table('sales_order')], 'main.entity_id = picked.order_id', []);
    }

    protected function table(string $name): string
    {
        return $this->resource->getTableName($name, $this->orders->getConnectionName());
    }

    /** @return array<int|string, string> */
    private function names(string $group): array
    {
        $names = [];
        if ($group === 'store') {
            foreach ($this->stores->getStores(true) as $store) {
                $names[(int) $store->getId()] = (string) $store->getName();
            }
            $names[0] = (string) __('Deleted store views'); // their orders have no store any more
        } elseif ($group === 'status') {
            $names = $this->options->getStatuses();
        } elseif ($group === 'customer_group') {
            $names = array_column($this->options->getCustomerGroups(), 'label', 'value');
        } elseif ($group === 'customer') {
            $names['0'] = (string) __('Guest orders');
        } elseif ($group === 'payment_method') {
            $names['__multiple__'] = (string) __('Multiple methods');
        }
        return $names;
    }

    /** @return array<string, string> group_key and aggregate expressions */
    abstract protected function aggregate(Select $select, string $group, string $day, string $rate): array;
}
