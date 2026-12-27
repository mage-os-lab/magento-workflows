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
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ConfiguredRecordsInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\GroupedReport;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Report\Ranking;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchConditionMeta;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * A preview can only read the reports listed by its controller. Keep the
 * permission check on the route, independent of any posted action code.
 */
abstract class AbstractReportPreview extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';
    protected const READ_PERMISSION = '';
    protected const SOURCE = '';
    protected const REPORTS = [];
    protected const RANKING = ['conditions', 'group_by', 'sort', 'direction', 'limit'];

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ActionPool $actions,
        private readonly SimulationContextFactory $contexts,
        private readonly RecordSearch $search,
        private readonly SearchConditionMeta $sources,
        private readonly StoreManagerInterface $stores,
        protected readonly ShopFormats $formats
    ) {
        parent::__construct($context, $logger);
    }

    public static function isAvailable(AuthorizationInterface $acl): bool
    {
        return $acl->isAllowed(self::ADMIN_RESOURCE)
            && $acl->isAllowed('MageOS_Workflows::manage')
            && $acl->isAllowed(static::READ_PERMISSION);
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return static::isAvailable($this->_authorization);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): Json
    {
        $this->releaseSession();
        /** @var \Magento\Framework\App\Request\Http $request */
        $request = $this->getRequest();
        $raw = $request->getPostValue('report');
        $report = is_string($raw) && strlen($raw) <= 65536 ? json_decode($raw, true, 32) : null;
        $kind = $report['grouped'] ?? '';
        if (!is_string($kind) || !isset(static::REPORTS[$kind])) {
            return $this->failure(400, __('Check the report settings.'));
        }
        [$code, $permitted] = static::REPORTS[$kind];
        $source = static::SOURCE === '' ? null : $this->sources->getSource(static::SOURCE);
        $action = $this->actions->has($code) ? $this->actions->get($code) : null;
        if (!$action instanceof SimulateableActionInterface || !$action instanceof ActionMetadataInterface
            || (static::SOURCE !== '' && !$source?->isAvailable())
        ) {
            return $this->failure(404, __('This report is not available in this shop.'));
        }
        if ($action->getAclResource() !== static::READ_PERMISSION || ($source && !$this->search->isAllowed($source))) {
            return $this->failure(403, __('You don\'t have permission to see this report.'));
        }

        $config = $report['settings'] ?? null;
        $websites = $report['websites'] ?? null;
        if (!is_array($config) || !is_array($websites) || !array_is_list($websites)
            || array_diff(array_keys($config), $permitted) || array_filter($config, 'is_string') !== $config
        ) {
            return $this->failure(400, __('Check the report settings.'));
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
                return $this->failure(422, __('Use Test to preview a report with values from another step or record.'));
            }
        }
        $problem = $source ? $this->search->getProblem($source, $config['conditions'] ?? '') : null;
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
        if (($config['report_mode'] ?? '') === 'query' && $action instanceof ConfiguredRecordsInterface) {
            $columns = $action instanceof GroupedReport
                ? $action->getQueryColumns($config)
                : ['fields' => $action->getConfiguredRecordFields($config), 'money' => Ranking::MONEY_COLUMNS];
            $response = $this->json($this->selectedColumns($output, $columns['fields'], $columns['money']));
        } else {
            $response = $this->json($this->present($output, $config, $kind));
        }
        $response->setHeader('Cache-Control', 'private, no-store', true);
        return $response;
    }

    /**
     * @param array<string, mixed> $output
     * @param array<string, string> $config
     * @return array<string, mixed>
     */
    abstract protected function present(array $output, array $config, string $kind): array;

    /**
     * Query previews only expose selected aggregate columns. No internal step data or sample records.
     *
     * @param array<string, mixed> $output
     * @param array<string, string> $fields
     * @param string[] $money
     * @return array<string, mixed>
     */
    private function selectedColumns(array $output, array $fields, array $money): array
    {
        $format = $this->formats->get(0);
        // A grouped row has both a key and a label. Show the label once, under the group heading.
        $dimension = isset($fields['label']) ? array_key_first($fields) : null;
        unset($fields['label']);
        $rows = [];
        foreach ($output['items'] as $item) {
            $cells = [];
            foreach ($fields as $column => $label) {
                $raw = (string) $item[$column];
                $cells[] = match (true) {
                    $column === $dimension => (string) $item['label'],
                    in_array($column, $money, true) => $format->formatMoney($raw, $output['currency']),
                    default => $format->formatNumber($raw),
                };
            }
            $rows[] = ['cells' => $cells];
        }
        return [
            'columns' => array_values($fields),
            'rows' => $rows,
            'total' => (int) $output['total'],
            'from' => isset($output['from']) ? $format->formatDate($format->parseDate($output['from']), 'medium') : '',
            'to' => isset($output['to']) ? $format->formatDate($format->parseDate($output['to']), 'medium') : '',
            'currency' => $output['currency'] ?? '',
        ];
    }

    /**
     * Return only the selected metric and group label, with no underlying records.
     *
     * @param array<string, mixed> $output
     * @param array<string, string> $config
     * @return array<string, mixed>
     */
    protected function groups(array $output, array $config, string $defaultMetric): array
    {
        $format = $this->formats->get(0);
        $metric = $config['sort'] ?? 'key';
        if ($metric === 'key') {
            $metric = $defaultMetric;
        }
        $money = in_array($metric, Ranking::MONEY_COLUMNS, true);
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
            'from' => isset($output['from']) ? $format->formatDate($format->parseDate($output['from']), 'medium') : '',
            'to' => isset($output['to']) ? $format->formatDate($format->parseDate($output['to']), 'medium') : '',
            'currency' => $money ? $output['currency'] : '',
            'metric' => $metric,
        ];
    }
}
