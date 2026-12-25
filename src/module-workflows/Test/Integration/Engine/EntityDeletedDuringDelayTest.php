<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Engine;

use Magento\Framework\Registry;
use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * An order that is deleted while its run waits ends the run as skipped, never
 * as a failure of the next action.
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class EntityDeletedDuringDelayTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testEntityDeletedDuringDelayResumesAsSkipped(): void
    {
        $order = $this->seededOrder();
        $orderId = (int) $order->getId();

        $workflow = $this->createWorkflow([
            'name' => 'delete during delay',
            'status' => WorkflowInterface::STATUS_ENABLED,
            'definition' => [
                'schema' => 1,
                'entry' => 'd1',
                'steps' => [
                    'd1' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => 's2'],
                    's2' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'post-delay'], 'next' => null],
                ],
            ],
        ]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            $orderId,
            (int) $order->getStoreId(),
            ['entity_id' => $orderId]
        );
        $id = (int) $execution->getExecutionId();

        // Park the delay.
        $this->om()->get(ExecuteConsumer::class)->process((string) $id);
        $this->assertSame(WorkflowExecutionInterface::STATUS_WAITING, $this->reloadExecution($id)->getStatus());

        $this->deleteOrder($orderId);

        $this->rewindTimestamp('mageos_workflow_execution_step', 'resume_at', $this->gmPast(120), 'execution_id', $id);
        $this->endWait($id);
        $this->om()->get(ResumeConsumer::class)->process((string) $id);

        $this->assertSame(WorkflowExecutionInterface::STATUS_SKIPPED, $this->reloadExecution($id)->getStatus());
    }

    /**
     * Deleted before the consumer got to it
     */
    public function testNothingStartsForAnOrderThatIsGone(): void
    {
        $order = $this->seededOrder();
        $orderId = (int) $order->getId();
        $workflow = $this->createWorkflow([
            'definition' => [
                'schema' => 1,
                'entry' => 's1',
                'steps' => [
                    's1' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'Ship it']],
                ],
            ],
        ]);
        $start = fn (array $trigger): int => (int) $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            $orderId,
            (int) $order->getStoreId(),
            ['entity_id' => $orderId] + $trigger
        )->getExecutionId();
        $gone = $start([]);
        $about = $start(['is_deleted' => true]);
        $this->deleteOrder($orderId);

        foreach ([$gone => 'skipped', $about => 'complete'] as $id => $status) {
            $this->om()->get(ExecuteConsumer::class)->process((string) $id);
            $this->assertSame($status, $this->reloadExecution($id)->getStatus());
            $this->assertSame([$status], array_column($this->stepRows($id), 'status'));
        }
    }

    private function deleteOrder(int $orderId): void
    {
        $registry = $this->om()->get(Registry::class);
        $registry->register('isSecureArea', true, true);
        $orderRepository = $this->om()->get(OrderRepositoryInterface::class);
        $orderRepository->delete($orderRepository->get($orderId));
    }
}
