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
}
