<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Engine;

use Magento\Framework\Event\ManagerInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Workflows that start each other: each runs once for an event and everything that follows from it
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 * @magentoAppIsolation enabled
 */
class OneRunPerChainTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->holdQueue();
    }

    /**
     * @param bool $eventsFirst whether all events arrive before the first run starts
     */
    #[DataProvider('orders')]
    public function testFiveWorkflowsThatAddACommentMakeFiveRuns(bool $eventsFirst): void
    {
        $ids = [];
        foreach (range(1, 5) as $number) {
            $ids[] = (int) $this->createWorkflow([
                'name' => 'Comment ' . $number,
                'triggerRef' => 'sales.order.comment_added',
                'definition' => ['schema' => 5, 'entry' => 'note', 'steps' => ['note' => [
                    'type' => 'action', 'action' => 'order.add_comment',
                    'config' => ['comment' => 'From workflow ' . $number], 'next' => null,
                ]]],
            ])->getWorkflowId();
        }
        $this->comment('First');
        $this->work($eventsFirst);
        self::assertSame(array_fill_keys($ids, 1), $this->countRuns());

        $this->comment('Second');
        $this->work($eventsFirst);
        self::assertSame(array_fill_keys($ids, 2), $this->countRuns(), 'Another comment is another event');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function orders(): array
    {
        return ['a run starts at once' => [false], 'all events arrive first' => [true]];
    }

    public function testARunWhoseConditionsDoNotMatchLeavesThePlaceToALaterOne(): void
    {
        $this->createWorkflow([
            'name' => 'Ship it',
            'triggerRef' => 'sales.order.comment_added',
            'definition' => ['schema' => 5, 'entry' => 'invoice', 'steps' => [
                'invoice' => ['type' => 'action', 'action' => 'order.create_invoice', 'config' => [], 'next' => 'hold'],
                'hold' => ['type' => 'action', 'action' => 'order.hold', 'config' => [], 'next' => 'free'],
                'free' => ['type' => 'action', 'action' => 'order.unhold', 'config' => [], 'next' => null],
            ]],
        ]);
        $onHold = (int) $this->createWorkflow([
            'name' => 'Only when it left the hold',
            'triggerRef' => 'sales.order.status_changed',
            'conditions' => $this->orderCondition('status', '==', 'processing'),
            'definition' => ['schema' => 5, 'entry' => 'note', 'steps' => [
                'note' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'Free'],
                    'next' => null],
            ]],
        ])->getWorkflowId();
        $this->comment('Go');
        $this->work();

        $runs = $this->db()->fetchPairs($this->db()->select()
            ->from($this->table('mageos_workflow_execution'), ['status', 'count' => 'COUNT(*)'])
            ->where('workflow_id = ?', $onHold)->group('status'));
        self::assertSame(1, (int) ($runs['complete'] ?? 0), (string) json_encode($runs));
    }

    public function testTheCommentAboutADecisionStartsNothing(): void
    {
        $this->createWorkflow([
            'triggerRef' => 'sales.order.comment_added',
            'definition' => ['schema' => 5, 'entry' => 'end', 'steps' => ['end' => ['type' => 'stop']]],
        ]);
        $this->om()->get(ManagerInterface::class)->dispatch('mageos_workflows_approval_decided', [
            'entity_type' => 'sales_order', 'entity_id' => $this->seededOrder()->getId(),
            'title' => 'Refund?', 'decision' => 'approved', 'decided_by' => 'anna', 'note' => '',
            'internal_note' => 'Too kind', 'is_for_customer' => false,
        ]);

        self::assertStringContainsString('Too kind', (string) $this->db()->fetchOne(
            $this->db()->select()->from($this->table('sales_order_status_history'), ['comment'])
                ->order('entity_id DESC')
        ));
        $this->work();
        self::assertSame([], $this->countRuns(), 'The note is only for the team');
    }

    private function comment(string $text): void
    {
        $order = $this->seededOrder();
        $order->addCommentToStatusHistory($text);
        $this->om()->get(OrderRepositoryInterface::class)->save($order);
    }

    /**
     * @return array<int, int> number of runs by workflow
     */
    private function countRuns(): array
    {
        return array_map('intval', $this->db()->fetchPairs(
            $this->db()->select()
                ->from($this->table('mageos_workflow_execution'), ['workflow_id', 'count' => 'COUNT(*)'])
                ->group('workflow_id')
                ->order('workflow_id')
        ));
    }
}
