<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Data;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\Select;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ChecksConfigInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ConfiguredOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchException;
use MageOS\Workflows\Model\Text\ShopFormat;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\WorkflowsSales\Model\Search\OrderSource;

/**
 * Number of orders and turnover of a period, for a daily or weekly report
 */
class SalesFigures extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ConfiguredOutputInterface,
    ConfigFieldTypesInterface,
    ChecksConfigInterface,
    SummarizesResultInterface
{
    private const PERIOD_CUSTOM = 'custom';

    /** period => first and last day */
    private const PERIODS = [
        'today' => ['today', 'today'],
        'yesterday' => ['yesterday', 'yesterday'],
        'last_7_days' => ['-7 days', 'yesterday'],
        'previous_7_days' => ['-14 days', '-8 days'],
        'last_30_days' => ['-30 days', 'yesterday'],
        'this_month' => ['first day of this month', 'today'],
        'last_month' => ['first day of last month', 'last day of last month'],
        'this_year' => ['first day of january this year', 'today'],
    ];

    public function __construct(
        private readonly RecordSearch $search,
        private readonly OrderSource $orders,
        private readonly Decimal $decimal,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ShopFormats $formats
    ) {
    }

    public function getCode(): string
    {
        return 'data.sales_figures';
    }

    public function getLabel(): string
    {
        return (string) __('Get Sales Figures');
    }

    public function getDescription(): string
    {
        return (string) __('See orders, revenue and refunds for one period or compare two periods.');
    }

    public function getGroup(): string
    {
        return (string) __('Get Data');
    }

    public function getAclResource(): ?string
    {
        return $this->orders->getAclResource();
    }

    public function getConfigFieldTypes(): array
    {
        return ['conditions' => self::CONDITIONS];
    }

    public function getConfigForm(): array
    {
        $isCustom = ['period' => [self::PERIOD_CUSTOM]];
        return [
            ['name' => 'period', 'label' => (string) __('Period'), 'type' => 'select', 'required' => true,
                'default' => 'yesterday',
                'options' => [
                    ['value' => 'today', 'label' => (string) __('Today')],
                    ['value' => 'yesterday', 'label' => (string) __('Yesterday')],
                    ['value' => 'last_7_days', 'label' => (string) __('Last 7 days, without today')],
                    ['value' => 'previous_7_days', 'label' => (string) __('The 7 days before the last 7 days')],
                    ['value' => 'last_30_days', 'label' => (string) __('Last 30 days, without today')],
                    ['value' => 'this_month', 'label' => (string) __('This month')],
                    ['value' => 'last_month', 'label' => (string) __('Last month')],
                    ['value' => 'this_year', 'label' => (string) __('This year')],
                    ['value' => self::PERIOD_CUSTOM, 'label' => (string) __('Other dates')],
                ]],
            ['name' => 'from', 'label' => (string) __('First Day'), 'type' => 'text', 'required' => true,
                'placeholder' => '2026-12-01', 'depends' => $isCustom],
            ['name' => 'to', 'label' => (string) __('Last Day'), 'type' => 'text', 'required' => true,
                'placeholder' => '2026-12-24', 'depends' => $isCustom],
            ...SalesComparison::fields(),
            ['name' => 'conditions', 'label' => (string) __('Only Orders That Match'), 'type' => 'conditions',
                'entity' => 'data.find_orders', 'required' => false,
                'help' => (string) __('Canceled orders never count. Refunds count against the original order date.')],
        ];
    }

    public function getOutputFields(): array
    {
        return $this->fields(true);
    }

    public function getConfiguredOutputFields(array $config): array
    {
        return $this->fields(!in_array($config['comparison'] ?? 'none', ['', 'none'], true));
    }

    /**
     * @return array<string, string>
     */
    private function fields(bool $compare): array
    {
        $fields = [
            'orders' => (string) __('Number of orders'),
            'revenue' => (string) __('Revenue'),
            'average' => (string) __('Average order value'),
            'items' => (string) __('Items sold'),
            'tax' => (string) __('Tax'),
            'shipping' => (string) __('Shipping costs'),
            'discounts' => (string) __('Discounts'),
            'refunded' => (string) __('Refunded'),
            'after_refunds' => (string) __('Revenue after refunds'),
            'from' => (string) __('First day'),
            'to' => (string) __('Last day'),
        ];
        $result = $fields + ['currency' => (string) __('Currency')];
        if (!$compare) {
            return $result;
        }
        foreach ($fields as $name => $label) {
            $result['comparison_' . $name] = (string) __('Comparison: %1', $label);
        }
        return $result + [
            'orders_change' => (string) __('Change in order count'),
            'revenue_change' => (string) __('Change in revenue'),
            'revenue_change_percent' => (string) __('Revenue change in percent (blank if comparing with zero)'),
            'after_refunds_change' => (string) __('Change in revenue after refunds'),
        ];
    }

    public function findConfigProblems(array $config): array
    {
        return SalesComparison::problems($config, true);
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        try {
            $websiteIds = $this->search->websitesFor($ctx);
            [$from, $to] = $this->getPeriod($config, $this->search->getTimezone($websiteIds));
            $comparison = SalesComparison::dates($config, $from, $to);
            $currency = (string) $this->scopeConfig->getValue(Currency::XML_PATH_CURRENCY_BASE);
            $conditions = $this->stringConfig($config, 'conditions') ?? '';
            $current = $this->totals($from, $to, $conditions, $websiteIds, 0, $comparison ? $currency : null);
            $db = $current->getConnection();
            if ($comparison === null) {
                $rows = [(array) $db->fetchRow($current)];
            } else {
                // Both totals are read in one statement, even for overlapping periods.
                $baseline = $this->totals($comparison[0], $comparison[1], $conditions, $websiteIds, 1, $currency);
                $rows = $db->fetchAssoc($db->select()->union([$current, $baseline], Select::SQL_UNION_ALL));
                if ($rows[0]['unknown_currency'] || $rows[1]['unknown_currency']) {
                    return ActionResult::failure((string) __(
                        'Some orders have no exchange rate to %1. Narrow the date range or filter by store view.',
                        $currency
                    ));
                }
            }
        } catch (SearchException $e) {
            return ActionResult::failure($e->getMessage());
        }
        $output = $this->figures($rows[0], $from, $to);
        $output['currency'] = $currency;
        if ($comparison !== null) {
            $other = $this->figures($rows[1], $comparison[0], $comparison[1]);
            foreach ($other as $name => $value) {
                $output['comparison_' . $name] = $value;
            }
            $output += $this->changes($output, $other);
        }
        return ActionResult::success($output);
    }

    /**
     * @param array<string, string|null> $figures
     * @return array<string, int|string>
     */
    private function figures(array $figures, string $from, string $to): array
    {
        unset($figures['period_index'], $figures['unknown_currency']);
        $count = (string) $figures['orders'];
        $output = [
            'orders' => (int) $count,
            'average' => $count === '0' ? '0' : $this->decimal->divide((string) $figures['revenue'], $count),
            'after_refunds' => $this->decimal->subtract($figures['revenue'] ?? '0', $figures['refunded'] ?? '0'),
        ] + $figures;
        foreach ($output as $name => $value) {
            if ($name !== 'orders') {
                $output[$name] = $this->decimal->format((string) ($value ?? '0'), $name === 'items' ? 0 : 2);
            }
        }
        return $output + ['from' => $from, 'to' => $to];
    }

    /**
     * @param array<string, int|string> $current
     * @param array<string, int|string> $other
     * @return array<string, int|string>
     */
    private function changes(array $current, array $other): array
    {
        $base = (string) $other['revenue'];
        $change = $this->decimal->subtract((string) $current['revenue'], $base);
        return [
            'orders_change' => (int) $current['orders'] - (int) $other['orders'],
            'revenue_change' => $this->decimal->format($change, 2),
            'revenue_change_percent' => $this->decimal->compare($base, '0') === 0 ? '' : $this->decimal->format(
                $this->decimal->divide($this->decimal->multiply($change, '100'), $base),
                2
            ),
            'after_refunds_change' => $this->decimal->format(
                $this->decimal->subtract((string) $current['after_refunds'], (string) $other['after_refunds']),
                2
            ),
        ];
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        if (!$this->search->isAllowed($this->orders)) {
            return ActionResult::failure((string) __('You don\'t have the permission to see these records.'));
        }
        $result = $this->execute($ctx, $config);
        if ($result->isFailure()) {
            return $result;
        }
        $output = $result->getOutput();
        return $this->simulated($this->summarizeResult($output), $output);
    }

    public function summarizeResult(array $output): string
    {
        if (!isset($output['orders'], $output['revenue'], $output['currency'], $output['from'], $output['to'])) {
            return '';
        }
        $format = $this->formats->get(0);
        $summary = (string) __(
            'Orders: %1, revenue: %2, from %3 to %4',
            $output['orders'],
            $format->formatMoney($output['revenue'], $output['currency']),
            $this->formatDay($output['from'], $format),
            $this->formatDay($output['to'], $format)
        );
        if (isset($output['comparison_from'])) {
            $summary .= "\n" . (string) __(
                'Comparison from %3 to %4. Orders: %1. Revenue: %2. Revenue change: %5. Change after refunds: %6.',
                $output['comparison_orders'],
                $format->formatMoney($output['comparison_revenue'], $output['currency']),
                $this->formatDay($output['comparison_from'], $format),
                $this->formatDay($output['comparison_to'], $format),
                $format->formatMoney($output['revenue_change'], $output['currency']),
                $format->formatMoney($output['after_refunds_change'], $output['currency'])
            );
        }
        return $summary;
    }

    private function formatDay(string $day, ShopFormat $format): string
    {
        try {
            return $format->formatDate($format->parseDate($day), 'medium');
        } catch (\Exception) {
            return $day; // Written by hand in the settings
        }
    }

    /**
     * @return array{0: string, 1: string} first and last day
     */
    private function getPeriod(array $config, \DateTimeZone $zone): array
    {
        $period = $this->stringConfig($config, 'period') ?? 'yesterday';
        if ($period === self::PERIOD_CUSTOM) {
            $days = [$this->stringConfig($config, 'from'), $this->stringConfig($config, 'to')];
            if (in_array(null, $days, true)) {
                throw new SearchException((string) __('Enter the first and the last day.'));
            }
            if (preg_match('/^\d{4}-/', $days[0]) && preg_match('/^\d{4}-/', $days[1]) && $days[0] > $days[1]) {
                throw new SearchException((string) __('The first day is after the last day.'));
            }
            return $days;
        }
        if (!isset(self::PERIODS[$period])) {
            throw new SearchException((string) __('Choose a period.'));
        }
        $today = new \DateTimeImmutable('today', $zone);
        return array_map(
            static fn (string $day): string => $today->modify($day)->format('Y-m-d'),
            self::PERIODS[$period]
        );
    }

    /**
     * In the main currency of the shop, like the sales reports
     *
     * @param int[] $websiteIds
     */
    private function totals(
        string $from,
        string $to,
        string $conditions,
        array $websiteIds,
        int $index,
        ?string $currency
    ): Select {
        $tree = ['conditions' => [
            ['attribute' => 'created_at', 'operator' => '>=', 'value' => $from],
            ['attribute' => 'created_at', 'operator' => '<=', 'value' => $to],
            ['attribute' => 'state', 'operator' => '!=', 'value' => Order::STATE_CANCELED],
        ]];
        if (!in_array(trim($conditions), ['', '[]', '{}'], true)) {
            $tree['conditions'][] = json_decode($conditions, true);
        }
        $select = $this->search->createSelect(
            $this->orders,
            (string) json_encode($tree),
            $websiteIds
        );
        $rate = 'IFNULL(main.base_to_global_rate, 1)';
        // A saved rate converts to the global currency at purchase time. It cannot
        // convert to a different currency chosen in the shop settings later.
        if ($currency !== null) {
            $code = $select->getConnection()->quote($currency);
            $rate = "IF(main.base_currency_code = $code, 1, main.base_to_global_rate)";
            $missing = "COALESCE(main.base_currency_code, '') <> $code AND ("
                . "COALESCE(main.global_currency_code, '') <> $code OR COALESCE(main.base_to_global_rate, 0) <= 0)";
        }
        $select->columns(array_map(static fn (string $sql) => new \Zend_Db_Expr($sql), [
            'period_index' => (string) $index,
            'unknown_currency' => isset($missing) ? "MAX(IF($missing, 1, 0))" : '0',
            'orders' => 'COUNT(*)',
            'revenue' => "SUM(main.base_grand_total * $rate)",
            'items' => 'SUM(main.total_qty_ordered)',
            'tax' => "SUM(main.base_tax_amount * $rate)",
            'shipping' => "SUM(main.base_shipping_amount * $rate)",
            'discounts' => "SUM(ABS(main.base_discount_amount) * $rate)",
            'refunded' => "SUM(main.base_total_refunded * $rate)",
        ]));
        return $select;
    }
}
