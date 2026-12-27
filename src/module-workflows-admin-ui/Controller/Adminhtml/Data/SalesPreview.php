<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

/**
 * Preview order figures, sales or ordered products.
 */
class SalesPreview extends AbstractReportPreview
{
    public const ACTION = 'data.sales_figures';
    protected const READ_PERMISSION = 'Magento_Sales::actions_view';
    protected const SOURCE = 'data.find_orders';
    private const GROUP_SETTINGS = ['report_mode', 'query', 'period', 'from', 'to', ...self::RANKING];
    protected const REPORTS = [
        '' => [self::ACTION, ['period', 'from', 'to', 'comparison', 'comparison_from', 'comparison_to', 'conditions']],
        'sales' => ['data.sales_report', self::GROUP_SETTINGS],
        'products' => ['data.product_report', self::GROUP_SETTINGS],
    ];

    /**
     * @inheritDoc
     */
    protected function present(array $output, array $config, string $kind): array
    {
        if ($kind !== '') {
            return $this->groups($output, $config, $kind === 'products' ? 'quantity' : 'revenue');
        }
        $data = ['currency' => $output['currency'], 'selected' => $this->period($output, '')];
        if (isset($output['comparison_from'])) {
            $data['comparison'] = $this->period($output, 'comparison_');
            $format = $this->formats->get(0);
            $data['change'] = [
                'revenue' => $format->formatMoney($output['revenue_change'], $output['currency']),
                'afterRefunds' => $format->formatMoney($output['after_refunds_change'], $output['currency']),
                'percent' => $output['revenue_change_percent'] === ''
                    ? ''
                    : $format->formatNumber($output['revenue_change_percent']) . '%',
            ];
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $output
     * @return array<string, string>
     */
    private function period(array $output, string $prefix): array
    {
        $format = $this->formats->get(0);
        $money = static fn (string $field): string => $format->formatMoney(
            $output[$prefix . $field],
            $output['currency']
        );
        $day = static fn (string $field): string => $format->formatDate(
            $format->parseDate($output[$prefix . $field]),
            'medium'
        );
        return [
            'from' => $day('from'),
            'to' => $day('to'),
            'orders' => $format->formatNumber((string) $output[$prefix . 'orders']),
            'revenue' => $money('revenue'),
            'refunded' => $money('refunded'),
            'afterRefunds' => $money('after_refunds'),
            'average' => $money('average'),
        ];
    }
}
