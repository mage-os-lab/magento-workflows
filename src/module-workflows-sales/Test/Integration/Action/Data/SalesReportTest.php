<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Test\Integration\Action\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsSales\Action\Data\SalesFigures;
use MageOS\WorkflowsSales\Action\Data\SalesReport;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class SalesReportTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const RANGE = ['period' => 'custom', 'from' => '2024-03-30', 'to' => '2024-04-01'];

    public function testTheSameWebsiteAndFiltersApplyOnBothSidesOfMidnight(): void
    {
        $scope = $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $websiteId = (int) $scope->getWebsiteId();
        $storeId = (int) $scope->getId();
        $workflow = $this->insertWorkflowRow([]);
        $this->db()->insert($this->table(WorkflowResource::LINK_TABLE), [
            'workflow_id' => $workflow,
            'website_id' => $websiteId,
        ]);
        $ctx = new ExecutionContext($this->om()->create(WorkflowExecution::class)->setWorkflowId($workflow));
        $zone = $this->om()->get(RecordSearch::class)->getTimezone([$websiteId]);
        $currency = $this->om()->get(ScopeConfigInterface::class)->getValue('currency/options/base');
        $foreign = $currency === 'EUR' ? 'USD' : 'EUR';
        $rows = [];
        foreach ([
            ['2024-03-26 23:59:59', $storeId, 500, 0],
            ['2024-03-27 00:00:00', $storeId, 40, 2, 'processing', 2],
            ['2024-03-29 23:59:59', $storeId, 20, 1],
            ['2024-03-30 00:00:00', $storeId, 60, 0],
            ['2024-04-01 23:59:59', $storeId, 65, 20],
            ['2024-04-02 00:00:00', $storeId, 500, 0],
            ['2024-03-29 10:00:00', $storeId, 500, 0, 'canceled'],
            ['2024-03-30 10:00:00', $storeId, 500, 0, 'canceled'],
            ['2024-03-29 10:00:00', 0, 500, 0],
            ['2024-03-30 10:00:00', 0, 500, 0],
            ['2024-03-29 10:00:00', $storeId, 500, 0, 'new'],
            ['2024-03-30 10:00:00', $storeId, 500, 0, 'new'],
        ] as $i => $order) {
            [$day, $store, $total, $refund] = $order;
            $rows[] = [
                'increment_id' => 'WFR-' . $i,
                'created_at' => (new \DateTimeImmutable($day, $zone))->setTimezone(new \DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s'),
                'store_id' => $store,
                'state' => $order[4] ?? 'processing',
                'status' => ($order[4] ?? '') === 'new' ? 'pending' : 'matching',
                'base_grand_total' => $total,
                'base_total_refunded' => $refund,
                'base_to_global_rate' => $order[5] ?? 1,
                'global_currency_code' => $currency,
                'base_currency_code' => isset($order[5]) ? $foreign : $currency,
            ];
        }
        $this->db()->insertMultiple($this->table('sales_order'), $rows);
        $action = $this->om()->get(SalesFigures::class);
        $config = self::RANGE + [
            'comparison' => 'previous_period',
            'conditions' => json_encode(['conditions' => [
                ['attribute' => 'status', 'operator' => '==', 'value' => 'matching'],
            ]], JSON_THROW_ON_ERROR),
        ];
        $result = $action->execute($ctx, $config);
        $this->assertFalse($result->isFailure(), (string) $result->getError());
        $report = $result->getOutput();
        $this->assertSame(2, $report['orders']);
        $this->assertSame('125.00', $report['revenue']);
        $this->assertSame('105.00', $report['after_refunds']);
        $this->assertSame('2024-03-27', $report['comparison_from']);
        $this->assertSame('2024-03-29', $report['comparison_to']);
        $this->assertSame(2, $report['comparison_orders']);
        $this->assertSame('100.00', $report['comparison_revenue']);
        $this->assertSame('5.00', $report['comparison_refunded']);
        $this->assertSame('95.00', $report['comparison_after_refunds']);
        $this->assertSame('50.00', $report['comparison_average']);
        $this->assertSame(0, $report['orders_change']);
        $this->assertSame('25.00', $report['revenue_change']);
        $this->assertSame('25.00', $report['revenue_change_percent']);
        $this->assertSame('10.00', $report['after_refunds_change']);
        $this->assertSame([], array_diff_key($report, $action->getOutputFields()));
        $preview = $action->simulate($ctx, $config)->getOutput();
        $this->assertSame('25.00', $preview['revenue_change']);
        $this->assertStringNotContainsString('WFR-', (string) json_encode($preview));
        $summary = $action->summarizeResult($report);
        $this->assertStringContainsString('Comparison', $summary);
        $this->assertStringNotContainsString('WFR-', $summary);

        $config['comparison'] = 'custom';
        $config['comparison_from'] = '2024-03-29';
        $config['comparison_to'] = '2024-04-01';
        $overlap = $action->execute($ctx, $config)->getOutput();
        $this->assertSame(2, $overlap['orders']);
        $this->assertSame(3, $overlap['comparison_orders']);
        $this->assertSame(-1, $overlap['orders_change']);
        $this->assertSame('-20.00', $overlap['revenue_change']);
        $this->assertSame('-13.79', $overlap['revenue_change_percent']);
        $this->assertSame('-19.00', $overlap['after_refunds_change']);
        $where = ['increment_id = ?' => 'WFR-2'];
        $this->db()->update($this->table('sales_order'), [
            'base_currency_code' => $foreign,
            'base_to_global_rate' => null,
        ], $where);
        $error = $action->execute($ctx, $config);
        $this->assertTrue($error->isFailure());
        $this->assertStringContainsString('exchange rate', (string) $error->getError());
        $this->assertSame([], $error->getOutput());
        // One period must not count the foreign amount as if it were the shop's own currency
        $single = $action->execute($ctx, ['comparison' => 'none', 'from' => '2024-03-29'] + $config);
        $this->assertTrue($single->isFailure());
        $this->assertStringContainsString('exchange rate', (string) $single->getError());
        $this->db()->update($this->table('sales_order'), [
            'global_currency_code' => $foreign,
            'base_to_global_rate' => 1,
        ], $where);
        $this->assertTrue($action->simulate($ctx, $config)->isFailure());
    }

    public function testWithoutAComparisonThereIsNoBaselineAndZeroNeverBecomesAGrowthRate(): void
    {
        $action = $this->om()->get(SalesFigures::class);
        $ctx = new ExecutionContext($this->om()->create(WorkflowExecution::class)->setWorkflowId(0));
        $config = self::RANGE + ['conditions' => json_encode(['conditions' => [
            ['attribute' => 'increment_id', 'operator' => '==', 'value' => 'no-order-has-this-number'],
        ]], JSON_THROW_ON_ERROR)];
        $single = $action->execute($ctx, $config)->getOutput();
        $this->assertSame(0, $single['orders']);
        $this->assertArrayNotHasKey('comparison_orders', $single);
        $config += ['comparison' => 'custom', 'comparison_from' => '2023-12-01', 'comparison_to' => '2023-12-10'];
        $comparison = $action->execute($ctx, $config)->getOutput();
        $this->assertSame('2023-12-10', $comparison['comparison_to']);
        $this->assertSame('0.00', $comparison['revenue_change']);
        $this->assertSame('', $comparison['revenue_change_percent']);
    }

    public function testTheCanceledPartOfAnOrderDoesNotCount(): void
    {
        $currency = $this->om()->get(ScopeConfigInterface::class)->getValue('currency/options/base');
        $order = [
            'created_at' => '2024-03-31 12:00:00',
            'store_id' => (int) $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView()->getId(),
            'state' => 'processing',
            'status' => 'partly',
            'global_currency_code' => $currency,
            'base_currency_code' => $currency,
            'base_to_global_rate' => 1,
            'base_grand_total' => 100,
            'base_tax_amount' => 16,
            'base_shipping_amount' => 10,
            'base_discount_amount' => -5,
            'total_qty_ordered' => 4,
        ];
        $this->db()->insert($this->table('sales_order'), ['increment_id' => 'WFR-WHOLE'] + $order);
        // Magento leaves the state at "processing" when a part was paid before the rest was canceled
        $this->db()->insert($this->table('sales_order'), [
            'increment_id' => 'WFR-PART', 'base_total_canceled' => 70, 'base_tax_canceled' => 12,
            'base_shipping_canceled' => 0, 'base_discount_canceled' => 4, 'base_total_refunded' => 30,
        ] + $order);
        $line = ['order_id' => $this->db()->lastInsertId($this->table('sales_order')), 'qty_ordered' => 4];
        $this->db()->insert($this->table('sales_order_item'), $line + ['qty_canceled' => 3]);
        $this->db()->insert($this->table('sales_order_item'), $line + [
            'qty_canceled' => 3, 'parent_item_id' => $this->db()->lastInsertId($this->table('sales_order_item')),
        ]);
        $ctx = new ExecutionContext($this->om()->create(WorkflowExecution::class)->setWorkflowId(0));
        $config = self::RANGE + ['conditions' => json_encode(['conditions' => [
            ['attribute' => 'status', 'operator' => '==', 'value' => 'partly'],
        ]], JSON_THROW_ON_ERROR)];

        $figures = $this->om()->get(SalesFigures::class)->execute($ctx, $config);

        $this->assertFalse($figures->isFailure(), (string) $figures->getError());
        $this->assertSame([
            'orders' => 2, 'average' => '65.00', 'after_refunds' => '100.00', 'revenue' => '130.00', 'items' => '5',
            'tax' => '20.00', 'shipping' => '20.00', 'discounts' => '6.00', 'refunded' => '30.00',
        ], array_diff_key($figures->getOutput(), ['from' => 1, 'to' => 1, 'currency' => 1]));

        $report = $this->om()->get(SalesReport::class)
            ->execute($ctx, $config + ['group_by' => 'status', 'sort' => 'revenue', 'direction' => 'desc']);
        $this->assertFalse($report->isFailure(), (string) $report->getError());
        $row = $report->getOutput()['items'][0];
        $this->assertSame(['130.00', '100.00', '65.00'], [$row['revenue'], $row['after_refunds'], $row['average']]);
    }
}
