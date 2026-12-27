<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Data;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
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
    DescribesOutputInterface,
    ConfigFieldTypesInterface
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
        return (string) __('Adds up the orders of a day, week or month: how many, turnover, average and more.');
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
            ['name' => 'conditions', 'label' => (string) __('Only Orders That Match'), 'type' => 'conditions',
                'entity' => 'data.find_orders', 'required' => false,
                'help' => (string) __('Canceled orders never count.')],
        ];
    }

    public function getOutputFields(): array
    {
        return [
            'orders' => (string) __('Number of orders'),
            'revenue' => (string) __('Revenue'),
            'average' => (string) __('Average order value'),
            'items' => (string) __('Items sold'),
            'tax' => (string) __('Tax'),
            'shipping' => (string) __('Shipping costs'),
            'discounts' => (string) __('Discounts'),
            'refunded' => (string) __('Refunded'),
            'currency' => (string) __('Currency'),
            'from' => (string) __('First day'),
            'to' => (string) __('Last day'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        try {
            $websiteIds = $this->search->getWorkflowWebsites((int) $ctx->getExecution()->getWorkflowId());
            [$from, $to] = $this->getPeriod($config, $this->search->getTimezone($websiteIds));
            $figures = $this->getFigures($from, $to, $this->stringConfig($config, 'conditions') ?? '', $websiteIds);
        } catch (SearchException $e) {
            return ActionResult::failure($e->getMessage());
        }
        $count = (string) $figures['orders'];
        $output = [
            'orders' => (int) $count,
            'average' => $count === '0' ? '0' : $this->decimal->divide((string) $figures['revenue'], $count),
        ] + $figures;
        foreach ($output as $name => $value) {
            if ($name !== 'orders') {
                $output[$name] = $this->decimal->format((string) ($value ?? '0'), $name === 'items' ? 0 : 2);
            }
        }
        return ActionResult::success($output + [
            'currency' => (string) $this->scopeConfig->getValue(Currency::XML_PATH_CURRENCY_BASE),
            'from' => $from,
            'to' => $to,
        ]);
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
        $format = $this->formats->get(0);
        return $this->simulated((string) __(
            'Orders: %1, revenue: %2, from %3 to %4',
            $output['orders'],
            $format->formatMoney($output['revenue'], $output['currency']),
            $this->formatDay($output['from'], $format),
            $this->formatDay($output['to'], $format)
        ), $output);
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
        return array_map(
            static fn (string $day): string => (new \DateTimeImmutable($day, $zone))->format('Y-m-d'),
            self::PERIODS[$period]
        );
    }

    /**
     * In the main currency of the shop, like the sales reports
     *
     * @param int[] $websiteIds
     * @return array<string, string|null>
     */
    private function getFigures(string $from, string $to, string $conditions, array $websiteIds): array
    {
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
        $select->columns(array_map(static fn (string $sql) => new \Zend_Db_Expr($sql), [
            'orders' => 'COUNT(*)',
            'revenue' => "SUM(main.base_grand_total * $rate)",
            'items' => 'SUM(main.total_qty_ordered)',
            'tax' => "SUM(main.base_tax_amount * $rate)",
            'shipping' => "SUM(main.base_shipping_amount * $rate)",
            'discounts' => "SUM(ABS(main.base_discount_amount) * $rate)",
            'refunded' => "SUM(main.base_total_refunded * $rate)",
        ]));
        return (array) $select->getConnection()->fetchRow($select);
    }
}
