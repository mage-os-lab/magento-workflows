<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Action\Data;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Validation\Check\SearchCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class OrderLinesTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testOnlyTheSelectedOrdersBringTheirVisibleLinesAndRefreshKeepsTheChoice(): void
    {
        $store = $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $websiteIds = [(int) $store->getWebsiteId()];
        $order = $this->order('A', (int) $store->getId());
        $item = $this->line($order, 'T-shirt');
        $this->line($order, 'T-shirt-blue', $item);
        $this->line($order, 'Bag');
        $this->line($this->order('B', (int) $store->getId()), 'Cup');
        $this->line($this->order('Other', 0), 'Another website');

        $get = $this->om()->get(ActionPool::class)->get('data.find_orders');
        $ctx = new ExecutionContext($this->om()->create(WorkflowExecution::class), simulation: true);
        $ctx->setPreviewWebsites($websiteIds);
        $settings = $this->graph()['steps']['get']['config'];
        $result = $get->simulate($ctx, $settings);
        self::assertFalse($result->isFailure(), (string) $result->getError());
        $orders = $result->getOutput()['items'];
        self::assertSame(2, $result->getOutput()['count']);
        self::assertSame(['T-shirt', 'Bag'], array_column($orders[0]['lines'], 'sku'));
        self::assertSame(['Cup'], array_column($orders[1]['lines'], 'sku'));
        self::assertSame('1.5 × T-shirt, 1.5 × Bag', $orders[0]['products']);
        self::assertSame($order, (int) $orders[0]['lines'][0]['order_id']);
        self::assertArrayNotHasKey('product_options', $orders[0]['lines'][0]);

        $this->db()->update($this->table('sales_order_item'), ['qty_ordered' => 3], ['item_id = ?' => $item]);
        self::assertSame(3.0, (float) $get->refresh($orders)[0]['lines'][0]['qty_ordered']);
        unset($settings['result']);
        $plain = $get->execute($ctx, $settings)->getOutput()['items'];
        self::assertArrayNotHasKey('lines', $plain[0]);
        self::assertArrayNotHasKey('lines', $get->refresh($plain)[0]);
        self::assertSame(['count' => 2], $get->execute($ctx, ['result' => 'count'] + $settings)->getOutput());

        $workflow = $this->createWorkflow(['definition' => $this->graph(), 'websiteIds' => $websiteIds]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), $order, 1);
        $id = (int) $execution->getExecutionId();
        $worker = $this->om()->get(Executor::class);
        $worker->execute($id);
        $worker->execute($id);
        $messages = [];
        foreach ($this->stepRows($id) as $row) {
            if ($row['step_key'] === 'log') {
                $messages[] = json_decode($row['result'], true)['output']['message'];
            }
        }
        self::assertSame(['WF-Line-A T-shirt', 'WF-Line-A Bag', 'WF-Line-B Cup'], $messages);
        self::assertSame('complete', $this->reloadExecution($id)->getStatus());
    }

    public function testThePickerExplainsBothLevelsEvenWhenTheShopHasNoOrders(): void
    {
        $catalog = $this->om()->get(VariableCatalog::class);
        $graph = $this->graph();
        $at = static fn (string $step, array $data): array => array_column(
            $catalog->getStepVariables(Definition::fromArray($data), $step, [], [], 'sales_order'),
            null,
            'path'
        );
        $lines = $at('lines', $graph)['item.lines'];
        self::assertSame('list', $lines['type']);
        self::assertContains('sku', $lines['columns']);
        self::assertContains('catalog_product', $lines['record_types']);
        $fields = $at('log', $graph);
        self::assertSame('Outer item', $fields['loop.parent.increment_id']['group']);
        self::assertSame('Current item', $fields['item.sku']['group']);
        self::assertArrayHasKey('item.qty_ordered', $fields);
        unset($graph['steps']['get']['config']['result']);
        self::assertArrayNotHasKey('item.lines', $at('lines', $graph));
    }

    public function testChangingBackToPlainOrdersMakesTheDependentLoopInvalid(): void
    {
        $graph = $this->graph();
        $check = $this->om()->get(SearchCheck::class);
        $findings = static fn (array $data): array => array_map(
            static fn ($finding): string => $finding->getCode(),
            $check->check(new ValidationSubject(json_encode($data, JSON_THROW_ON_ERROR), null), new ValidationContext())
        );
        self::assertSame([], $findings($graph));
        $graph['steps']['get']['config']['result'] = 'records';
        self::assertSame([SearchCheck::CODE_LIST_REQUIRED], $findings($graph));
    }

    private function order(string $number, int $store): int
    {
        $this->db()->insert($this->table('sales_order'), [
            'increment_id' => 'WF-Line-' . $number, 'status' => 'wf_lines', 'state' => 'processing', 'store_id' => $store,
        ]);
        return (int) $this->db()->lastInsertId();
    }

    private function line(int $order, string $sku, ?int $parent = null): int
    {
        $this->db()->insert($this->table('sales_order_item'), [
            'order_id' => $order, 'sku' => $sku, 'name' => $sku, 'qty_ordered' => 1.5, 'parent_item_id' => $parent,
        ]);
        return (int) $this->db()->lastInsertId();
    }

    /** @return array<string, mixed> */
    private function graph(): array
    {
        $config = [
            'conditions' => '{"conditions":[{"attribute":"status","operator":"==","value":"wf_lines"}]}',
            'result' => 'with_lines', 'sort' => 'increment_id', 'direction' => 'asc',
        ];
        return ['schema' => 5, 'entry' => 'get', 'steps' => [
            'get' => ['type' => 'action', 'action' => 'data.find_orders', 'config' => $config, 'next' => 'orders'],
            'orders' => ['type' => 'foreach', 'list' => 'steps.get.items', 'body' => 'lines', 'next' => null],
            'lines' => ['type' => 'foreach', 'list' => 'item.lines', 'body' => 'log', 'next' => null],
            'log' => ['type' => 'action', 'action' => 'flow.log',
                'config' => ['message' => '{{ loop.parent.increment_id }} {{ item.sku }}'], 'next' => null],
        ]];
    }
}
