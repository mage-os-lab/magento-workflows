<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchConditionMeta;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Test just the sales report while the merchant is setting it up.
 * Never dispatch a posted action or return a record, trigger or execution trace.
 */
class SalesPreview extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';
    public const ACTION = 'data.sales_figures';
    private const GROUPS = ['sales' => 'data.sales_report', 'products' => 'data.product_report'];
    private const GROUP_SETTINGS = ['period', 'from', 'to', 'conditions', 'group_by', 'sort', 'direction', 'limit'];
    private const SETTINGS = [
        'period', 'from', 'to', 'comparison', 'comparison_from', 'comparison_to', 'conditions',
    ];

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ActionPool $actions,
        private readonly SimulationContextFactory $contexts,
        private readonly RecordSearch $search,
        private readonly SearchConditionMeta $sources,
        private readonly StoreManagerInterface $stores,
        private readonly ShopFormats $formats
    ) {
        parent::__construct($context, $logger);
    }

    public static function isAvailable(AuthorizationInterface $acl): bool
    {
        return $acl->isAllowed(self::ADMIN_RESOURCE)
            && $acl->isAllowed('MageOS_Workflows::manage')
            && $acl->isAllowed('Magento_Sales::actions_view');
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return self::isAvailable($this->_authorization);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): Json
    {
        $this->releaseSession();
        $raw = $this->getRequest()->getPostValue('report');
        $report = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true, 32) : null;
        $grouped = $report['grouped'] ?? null;
        if ($grouped !== null && (!is_string($grouped) || !isset(self::GROUPS[$grouped]))) {
            return $this->failure(400, __('Check the sales report settings.'));
        }
        $code = $grouped === null ? self::ACTION : self::GROUPS[$grouped];
        $source = $this->sources->getSource('data.find_orders');
        $action = $this->actions->has($code) ? $this->actions->get($code) : null;
        if (!$source || !$source->isAvailable() || !$action instanceof SimulateableActionInterface) {
            return $this->failure(404, __('Get Sales Figures is not available in this shop.'));
        }
        if (!$this->search->isAllowed($source)) {
            return $this->failure(403, __('You don\'t have permission to see orders.'));
        }

        $permitted = $grouped === null ? self::SETTINGS : self::GROUP_SETTINGS;
        $config = $report['settings'] ?? null;
        $websites = $report['websites'] ?? null;
        if (!is_array($config) || !is_array($websites) || !array_is_list($websites)
            || array_diff(array_keys($config), $permitted) || array_filter($config, 'is_string') !== $config
        ) {
            return $this->failure(400, __('Check the sales report settings.'));
        }
        $available = $this->stores->getWebsites();
        foreach ($websites as $id) {
            if (!is_int($id) || $id <= 0 || !isset($available[$id])) {
                return $this->failure(400, __('Check the websites in Settings.'));
            }
        }
        sort($websites);
        foreach ($config as $value) {
            if (str_contains($value, '{{') || str_contains($value, '{%')) {
                return $this->failure(422, __('Use Test to preview sales with values from another step or record.'));
            }
        }
        $problem = $this->search->getProblem($source, $config['conditions'] ?? '');
        if ($problem !== null) {
            return $this->failure(422, $problem);
        }
        $context = $this->contexts->create(0, 'none', 0, 0, [], '');
        $context->setPreviewWebsites(array_values(array_unique($websites)));
        $result = $action->simulate($context, $config);
        if ($result->isFailure()) {
            return $this->failure(422, (string) $result->getError());
        }
        $output = $result->getOutput();
        if ($grouped !== null) {
            $response = $this->json($this->groups($output, $config, $grouped));
            $response->setHeader('Cache-Control', 'private, no-store', true);
            return $response;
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
        $response = $this->json($data);
        $response->setHeader('Cache-Control', 'private, no-store', true);
        return $response;
    }

    /**
     * Return only the selected metric and group label, with no underlying records.
     *
     * @param array<string, mixed> $output
     * @param array<string, string> $config
     * @return array<string, mixed>
     */
    private function groups(array $output, array $config, string $report): array
    {
        $format = $this->formats->get(0);
        $metric = $config['sort'] ?? 'key';
        if ($metric === 'key') {
            $metric = $report === 'products' ? 'quantity' : 'revenue';
        }
        $money = in_array($metric, ['revenue', 'after_refunds', 'paid', 'refunded', 'net_paid', 'average', 'subtotal'], true);
        $rows = [];
        foreach ($output['items'] as $row) {
            $raw = (string) $row[$metric];
            $rows[] = [
                'label' => (string) $row['label'],
                'value' => $money ? $format->formatMoney($raw, $output['currency']) : $format->formatNumber($raw),
                'number' => (float) $raw,
            ];
        }
        return [
            'rows' => $rows,
            'total' => (int) $output['total'],
            'from' => $format->formatDate($format->parseDate($output['from']), 'medium'),
            'to' => $format->formatDate($format->parseDate($output['to']), 'medium'),
            'currency' => $money ? $output['currency'] : '',
            'metric' => $metric,
        ];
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
