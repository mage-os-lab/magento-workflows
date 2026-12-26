<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Message\MessageInterface;
use Magento\Sales\Model\Order;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * "Run a workflow" for the orders ticked in the order grid
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class MassStartTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/execution/massStart';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manual_run';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    /**
     * @magentoDataFixture Magento/Sales/_files/order_list.php
     */
    public function testStartsOnceForEachSelectedOrder(): void
    {
        $orders = $this->orderIds();
        $workflowId = $this->workflow();

        $this->start(['workflow_id' => $workflowId, 'selected' => [$orders[0], $orders[1], $orders[1]]]);

        self::assertSame([$orders[0], $orders[1]], $this->startedFor($workflowId));
        self::assertSame(
            [$this->_auth->getUser()->getUserName()],
            array_values(array_unique($this->db()->fetchCol(
                $this->db()->select()->from($this->table('mageos_workflow_execution'), 'started_by')
            )))
        );
        $this->assertSessionMessages(
            self::equalTo(['2 runs start in a moment. Here you see how they go.']),
            MessageInterface::TYPE_SUCCESS
        );
        $this->assertRedirect(self::stringContains('mageos_workflows/execution/index'));
    }

    /**
     * The grid then sends what is not selected
     *
     * @magentoDataFixture Magento/Sales/_files/order_list.php
     */
    public function testSelectAllLeavesOutWhatWasUnticked(): void
    {
        $orders = $this->orderIds();
        $workflowId = $this->workflow();

        $this->start(['workflow_id' => $workflowId, 'excluded' => [$orders[0]]]);

        self::assertSame(array_slice($orders, 1), $this->startedFor($workflowId));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order_list.php
     */
    public function testStartsNothingForTooManyRecords(): void
    {
        $workflowId = $this->workflow();

        $this->start(['workflow_id' => $workflowId, 'selected' => [...$this->orderIds(), ...range(100001, 100050)]]);

        self::assertSame([], $this->startedFor($workflowId));
        $this->assertSessionMessages(self::equalTo(['Select up to 50 entries at a time.']));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order_list.php
     */
    public function testARecordThatIsGoneDoesntStopTheOthers(): void
    {
        $order = $this->orderIds()[0];
        $workflowId = $this->workflow();

        $this->start(['workflow_id' => $workflowId, 'selected' => [100001, $order]]);

        self::assertSame([$order], $this->startedFor($workflowId));
        $this->assertSessionMessages(
            self::equalTo(['Record 100001 doesn&#039;t exist.']),
            MessageInterface::TYPE_WARNING
        );
    }

    public function testRefusesAWorkflowForAnotherKindOfRecordAndOneThatIsOff(): void
    {
        $this->start(['workflow_id' => $this->workflow(), 'selected' => [1], 'namespace' => 'customer_listing']);
        $this->assertSessionMessages(self::equalTo(['This workflow can&#039;t run for the selected entries.']));

        $this->resetRequest();
        $off = $this->workflow(WorkflowInterface::STATUS_DISABLED);
        $this->start(['workflow_id' => $off, 'selected' => [1]]);
        self::assertSame([], $this->startedFor($off));
    }

    public function testAsksForASelection(): void
    {
        $this->start(['workflow_id' => $this->workflow(), 'selected' => ['0', 'x']]);

        $this->assertSessionMessages(self::equalTo(['Select at least one entry.']));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function start(array $params): void
    {
        $this->getRequest()->setMethod('POST');
        $this->getRequest()->setParams($params + ['namespace' => 'sales_order_grid']);
        $this->getRequest()->setPostValue($params + ['namespace' => 'sales_order_grid']);
        $this->dispatch($this->uri);
    }

    private function workflow(int $status = WorkflowInterface::STATUS_ENABLED): int
    {
        $this->db()->delete($this->table('mageos_workflow_execution'));

        return (int) $this->createWorkflow(['status' => $status, 'triggerType' => 'manual', 'triggerRef' => '',
            'definition' => ['schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']]],
        ])->getWorkflowId();
    }

    /**
     * @return int[]
     */
    private function startedFor(int $workflowId): array
    {
        return array_map('intval', $this->db()->fetchCol(
            $this->db()->select()->from($this->table('mageos_workflow_execution'), 'entity_id')
                ->where('workflow_id = ?', $workflowId)->order('entity_id')
        ));
    }

    /**
     * @return int[]
     */
    private function orderIds(): array
    {
        $ids = array_map('intval', $this->om()->create(Order::class)->getCollection()->getAllIds());
        sort($ids);
        return $ids;
    }
}
