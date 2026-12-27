<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Action\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Module\Manager;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\GroupedReport;
use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Report\Ranking;
use MageOS\Workflows\Model\Report\ReportQuery;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchException;
use MageOS\WorkflowsInventory\Model\Search\StockSource;

/**
 * Current on-hand stock, in the same units as Get Stock. A source contributes
 * once even if it supplies several of the websites selected for this workflow.
 */
class InventoryReport extends GroupedReport
{
    public function __construct(
        private readonly RecordSearch $search,
        private readonly StockSource $stock,
        private readonly ResourceConnection $resource,
        private readonly Manager $modules,
        private readonly Decimal $decimal
    ) {
    }

    public function getCode(): string
    {
        return 'data.inventory_report';
    }

    public function getLabel(): string
    {
        return (string) __('Group Inventory');
    }

    public function getDescription(): string
    {
        return (string) __('Rank stock by quantity on hand or find groups with the most out-of-stock items.');
    }

    public function getAclResource(): ?string
    {
        return $this->stock->getAclResource();
    }

    protected function mayRead(): bool
    {
        return $this->search->isAllowed($this->stock);
    }

    public function getConfigForm(): array
    {
        return [
            ...parent::getConfigForm(),
            ['name' => 'conditions', 'label' => (string) __('Only Stock That Matches'), 'type' => 'conditions',
                'entity' => 'data.find_stock', 'required' => false,
                'help' => (string) __('Current quantities on hand, before reservations. Each source counts once.')],
        ];
    }

    protected function queryLanguage(): ReportQuery
    {
        $groups = $this->groups();
        return new ReportQuery(
            ['inventory'],
            $groups,
            $this->metrics(),
            ['quantity_on_hand' => 'quantity'],
            [...array_keys($groups), 'quantity'],
            false
        );
    }

    protected function queryFilterProblem(string $conditions): ?string
    {
        return $this->search->getProblem($this->stock, $conditions);
    }

    protected function groups(): array
    {
        $groups = [
            'sku' => (string) __('SKU'),
            'type_id' => (string) __('Product Type'),
            'is_in_stock' => (string) __('Stock Status'),
        ];
        if ($this->stock->hasSources()) {
            $groups['source_code'] = (string) __('Inventory Source');
        }
        return $groups;
    }

    protected function metrics(): array
    {
        return [
            'quantity' => (string) __('Quantity on hand'),
            'products' => (string) __('Distinct products'),
            'stock_rows' => (string) __('Stock records'),
            'out_of_stock' => (string) __('Records marked out of stock'),
            'depleted' => (string) __('Records at zero or below'),
        ];
    }

    protected function report(ExecutionContextInterface $ctx, array $config): array
    {
        $websites = $this->search->websitesFor($ctx);
        return $this->selectColumns(
            $config,
            new \DateTimeZone('UTC'),
            fn (array $settings): array => $this->read($settings, $websites)
        );
    }

    /**
     * @param array<string, mixed> $config
     * @param int[] $websites
     * @return array<string, mixed>
     */
    private function read(array $config, array $websites): array
    {
        $fields = $this->stock->getFields();
        $group = (string) ($config['group_by'] ?? 'sku');
        $quantity = $fields['quantity']->column;
        $status = $fields['is_in_stock']->column;
        $select = $this->search->createSelect(
            $this->stock,
            (string) ($config['conditions'] ?? ''),
            $websites,
            [
                ...($group === 'all' ? [] : [$fields[$group]]),
                $fields['quantity'],
                $fields['is_in_stock'],
                $fields['product_id'],
            ]
        );
        if ($websites !== [] && $this->stock->hasSources()) {
            $this->restrictSources($select, $websites);
        }
        $select->columns([
            'group_key' => $group === 'all' ? new \Zend_Db_Expr("'all'") : $fields[$group]->column,
            'quantity' => new \Zend_Db_Expr("SUM(COALESCE($quantity, 0))"),
            'products' => new \Zend_Db_Expr('COUNT(DISTINCT product.entity_id)'),
            'stock_rows' => new \Zend_Db_Expr('COUNT(*)'),
            'out_of_stock' => new \Zend_Db_Expr("SUM(IF($status = 1, 0, 1))"),
            'depleted' => new \Zend_Db_Expr("SUM(IF(COALESCE($quantity, 0) <= 0, 1, 0))"),
        ])->group('group_key');
        $rows = Ranking::read($select, $config, $this->metrics());
        $labels = match ($group) {
            'is_in_stock' => ['0' => (string) __('Out of Stock'), '1' => (string) __('In Stock')],
            'source_code' => $this->stock->getSourceNames(),
            'type_id' => array_column($fields['type_id']->getOptions(), 'label', 'value'),
            default => [],
        };
        $items = [];
        foreach (Ranking::visible($rows) as $row) {
            $key = (string) $row['group_key'];
            $items[] = [
                'key' => $key,
                'label' => (string) ($labels[$key] ?? $key),
                'quantity' => $this->decimal->round((string) $row['quantity'], 4),
                'products' => (int) $row['products'],
                'stock_rows' => (int) $row['stock_rows'],
                'out_of_stock' => (int) $row['out_of_stock'],
                'depleted' => (int) $row['depleted'],
            ];
        }
        return Ranking::output($items, (int) ($rows[0]['row_count'] ?? 0));
    }

    /**
     * A shared SKU can be stocked at a warehouse serving only another website.
     *
     * @param int[] $websites
     * @throws SearchException
     */
    private function restrictSources(Select $select, array $websites): void
    {
        if (!$this->modules->isEnabled('Magento_InventorySales')) {
            throw new SearchException((string) __('Cannot check which inventory sources supply these websites.'));
        }
        $matching = $select->getConnection()->select()
            ->from(['link' => $this->resource->getTableName('inventory_source_stock_link')], ['source_code'])
            ->joinInner(
                ['channel' => $this->resource->getTableName('inventory_stock_sales_channel')],
                'channel.stock_id = link.stock_id',
                []
            )
            ->joinInner(['website' => $this->resource->getTableName('store_website')], 'website.code = channel.code', [])
            ->where('channel.type = ?', 'website')
            ->where('website.website_id IN (?)', array_map('intval', $websites));
        $select->where('main.source_code IN (?)', $matching);
    }
}
