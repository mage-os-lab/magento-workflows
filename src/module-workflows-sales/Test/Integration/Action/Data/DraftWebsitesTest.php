<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Action\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\DryRun\DryRunRequest;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsSales\Action\Data\SalesFigures;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class DraftWebsitesTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testTheDraftCanNarrowOrClearTheScopeWithoutChangingALiveReport(): void
    {
        $store = $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $website = (int) $store->getWebsiteId();
        $currency = $this->om()->get(ScopeConfigInterface::class)->getValue('currency/options/base');
        foreach ([0, (int) $store->getId()] as $id) {
            $this->db()->insert($this->table('sales_order'), [
                'increment_id' => 'Draft-Websites-' . $id,
                'store_id' => $id,
                'state' => 'processing',
                'status' => 'draft_scope',
                'base_grand_total' => $id === 0 ? 300 : 70,
                'base_currency_code' => $currency,
                'base_to_global_rate' => 1,
                'created_at' => '2024-12-10 14:00:00',
            ]);
        }
        $conditions = json_encode(['conditions' => [
            ['attribute' => 'status', 'operator' => '==', 'value' => 'draft_scope'],
        ]], JSON_THROW_ON_ERROR);
        $config = ['period' => 'custom', 'from' => '2024-12-09', 'to' => '2024-12-11', 'conditions' => $conditions];
        $definition = json_encode(['schema' => 5, 'entry' => 'orders', 'steps' => [
            'orders' => [
                'type' => 'action',
                'action' => 'data.find_orders',
                'config' => ['conditions' => $conditions, 'limit' => 10],
                'next' => 'count',
            ],
            'count' => [
                'type' => 'action',
                'action' => 'data.find_orders',
                'config' => ['conditions' => $conditions, 'result' => 'count', 'limit' => 1],
                'next' => 'sales',
            ],
            'sales' => ['type' => 'action', 'action' => 'data.sales_figures', 'config' => $config, 'next' => null],
        ]], JSON_THROW_ON_ERROR);
        $test = function (?int $workflowId, array $sites) use ($definition): array {
            $trace = $this->om()->get(DryRunService::class)->run(new DryRunRequest(
                $definition,
                null,
                'none',
                workflowId: $workflowId,
                workflowName: 'Test these websites',
                triggerType: 'schedule',
                triggerRef: '{"rules":[{"every":"day","at":"07:00"}]}',
                websiteIds: $sites
            ));
            $this->assertFalse($trace->hasErrors());
            $this->assertCount(3, $trace->getSteps());
            [$orders, $count, $sales] = $trace->getSteps();
            $this->assertSame($orders->getOutput()['count'], $count->getOutput()['count']);
            $this->assertArrayNotHasKey('items', $count->getOutput());
            $this->assertArrayNotHasKey('comparison_from', $sales->getOutput());
            $this->assertArrayNotHasKey('revenue_change', $sales->getOutput());
            return [$orders->getOutput()['count'], $sales->getOutput()['orders'], $sales->getOutput()['revenue']];
        };
        $this->assertSame([1, 1, '70.00'], $test(null, [$website]));
        $this->assertSame([2, 2, '370.00'], $test(null, []));

        $id = $this->insertWorkflowRow([]);
        $this->db()->insert($this->table(WorkflowResource::LINK_TABLE), ['workflow_id' => $id, 'website_id' => $website]);
        $this->assertSame([2, 2, '370.00'], $test($id, []));
        $this->assertSame([1, 1, '70.00'], $test($id, [$website]));
        $live = new ExecutionContext($this->om()->create(WorkflowExecution::class)->setWorkflowId($id));
        $live->setPreviewWebsites([]);
        $this->assertNull($live->getPreviewWebsites());
        $result = $this->om()->get(SalesFigures::class)->execute($live, $config);
        $this->assertSame('70.00', $result->getOutput()['revenue']);
    }
}
