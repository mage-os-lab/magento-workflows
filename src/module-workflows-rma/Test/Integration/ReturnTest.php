<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Integration;

use Magento\Sales\Model\Order;
use MageOS\RMA\Api\RmaManagementInterface;
use MageOS\RMA\Api\RMARepositoryInterface;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * A return from the request to its end
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class ReturnTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->needsModule('MageOS_RMA');
        $this->holdQueue();
    }

    public function testARequestIsApprovedAndTheApprovalStartsTheNextWorkflow(): void
    {
        $approve = $this->workflow('sales.return.requested', 'sales_order', [
            ['return.change_status', [
                'status' => 'approved',
                'comment' => 'Send it back, {{ trigger.return.customer_name }}',
                'comment_visible' => '1',
            ]],
        ]);
        $approved = $this->workflow('sales.return.approved', 'sales_order', [
            ['order.add_comment', ['comment' => '{{ trigger.return.increment_id }}: {{ trigger.return.status }}']],
        ]);
        $return = $this->request();
        $this->work();

        $orderId = (int) $this->seededOrder()->getId();
        $run = $this->onlyRun($approve);
        self::assertSame([$orderId, 'complete'], [$run['entity'], $run['status']], $run['error']);
        self::assertSame('approved', $this->getStatus((int) $return->getEntityId()));
        $comment = $this->db()->fetchRow('SELECT * FROM ' . $this->table('rma_comment') . ' ORDER BY entity_id DESC');
        self::assertSame('Send it back, Jane Doe', $comment['comment']);
        self::assertSame(1, (int) $comment['is_visible_to_customer']);
        self::assertSame('complete', $this->onlyRun($approved)['status'], $this->onlyRun($approved)['error']);
        self::assertSame(
            $return->getIncrementId() . ': Approved',
            current($this->seededOrder()->getStatusHistories())->getComment()
        );
    }

    public function testAStatusThatIsGoneOrAReturnThatIsMissingFails(): void
    {
        $gone = $this->workflow('sales.return.requested', 'sales_order', [
            ['return.change_status', ['status' => 'in_the_mail']],
            ['order.add_comment', ['comment' => 'Never']],
        ]);
        $none = $this->workflow('sales.order.comment_added', 'sales_order', [
            ['return.change_status', ['status' => 'approved']],
        ]);
        $same = $this->workflow('sales.return.requested', 'sales_order', [
            ['return.change_status', ['status' => 'new_request']],
        ]);
        $return = $this->request();
        $order = $this->seededOrder();
        $order->addCommentToStatusHistory('Go');
        $order->save();
        $this->work();

        foreach ([$gone => 'in_the_mail', $none => 'no return'] as $id => $error) {
            $run = $this->onlyRun($id);
            self::assertSame(['failed', ['failed']], [$run['status'], $run['steps']], $error);
            self::assertStringContainsString($error, $run['error']);
        }
        self::assertSame(['skipped'], $this->onlyRun($same)['steps']);
        self::assertSame('new_request', $this->getStatus((int) $return->getEntityId()));
    }

    private function request(): \MageOS\RMA\Api\Data\RMAInterface
    {
        $order = $this->seededOrder();
        $item = current($order->getItems());
        $item->setQtyInvoiced(2)->setQtyShipped(2);
        $order->setState(Order::STATE_COMPLETE)->setStatus(Order::STATE_COMPLETE)->save();
        $first = fn (string $table): int => (int) $this->db()->fetchOne(
            'SELECT MIN(entity_id) FROM ' . $this->table($table)
        );
        return $this->om()->get(RmaManagementInterface::class)->createRma(
            $order,
            null,
            'jane@example.com',
            'Jane Doe',
            $first('rma_reason'),
            $first('rma_resolution_type'),
            [(int) $item->getId() => ['qty_requested' => 1, 'condition_id' => null]]
        );
    }

    private function getStatus(int $returnId): string
    {
        $statusId = $this->om()->create(RMARepositoryInterface::class)->get($returnId)->getStatusId();
        return (string) $this->db()->fetchOne(
            'SELECT code FROM ' . $this->table('rma_status') . ' WHERE entity_id = ?',
            [$statusId]
        );
    }
}
