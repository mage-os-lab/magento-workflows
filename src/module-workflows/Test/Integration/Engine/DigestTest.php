<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Engine;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Cron\FlushBatches;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Combine as OrderCombine;
use PHPUnit\Framework\TestCase;

/**
 * Events that are collected for one digest, with everything wired by Magento
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 * @magentoAppIsolation enabled
 */
class DigestTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testCollectsEventsAndStartsOneRunForAllOfThem(): void
    {
        $workflow = $this->createDigest();
        $this->dispatchOrders($workflow, ['100000001', '100000002', '100000002']);
        $this->assertSame([], $this->executionIds($workflow), 'Nothing runs before the digest is due');

        $this->closeWindow($workflow);

        $executionIds = $this->executionIds($workflow);
        $this->assertCount(1, $executionIds);
        $this->om()->get(ExecuteConsumer::class)->process((string) $executionIds[0]);

        $execution = $this->reloadExecution($executionIds[0]);
        $this->assertSame('complete', $execution->getStatus());
        $this->assertSame(WorkflowInterface::TRIGGER_TYPE_EVENT, $execution->getTriggerType());
        $this->assertStringContainsString(
            'digest-100000001, digest-100000002',
            (string) $this->stepRows($executionIds[0])[0]['input'],
            'An order with two events is listed once'
        );
    }

    public function testAnEventDuringTheSendingIsInTheNextDigest(): void
    {
        $workflow = $this->createDigest();
        $this->dispatchOrders($workflow, ['100000001']);
        // Another process has started to send it
        $this->db()->update(
            $this->table('mageos_workflow_batch'),
            ['status' => 'flushing', 'flushing_at' => gmdate('Y-m-d H:i:s')],
            ['workflow_id = ?' => $workflow->getWorkflowId()]
        );
        $this->dispatchOrders($workflow, ['100000002']);

        $this->closeWindow($workflow);

        $executionIds = $this->executionIds($workflow);
        $this->assertCount(1, $executionIds);
        $this->om()->get(ExecuteConsumer::class)->process((string) $executionIds[0]);
        $input = (string) $this->stepRows($executionIds[0])[0]['input'];
        $this->assertStringContainsString('digest-100000002', $input);
        $this->assertStringNotContainsString('digest-100000001', $input);
    }

    public function testADigestCanCheckHowMuchThereIs(): void
    {
        $workflow = $this->createDigest(['check' => [
            'type' => 'branch',
            'conditions_serialized' => (string) json_encode([
                'type' => OrderCombine::class,
                'aggregator' => 'all',
                'value' => '1',
                'conditions' => [
                    ['type' => CompareValue::class, 'attribute' => 'trigger.count', 'operator' => '==', 'value' => '2'],
                    ['type' => TriggerData::class, 'attribute' => 'count', 'operator' => '==', 'value' => '2'],
                ],
            ]),
            'on_true' => 's1',
            'on_false' => null,
        ]]);
        $this->dispatchOrders($workflow, ['100000001', '100000002']);
        $this->closeWindow($workflow);

        $executionId = $this->executionIds($workflow)[0];
        $this->om()->get(ExecuteConsumer::class)->process((string) $executionId);

        $this->assertSame(['check', 's1'], array_column($this->stepRows($executionId), 'step_key'));
    }

    /**
     * @param array<string, array<string, mixed>> $first a step before the text
     */
    private function createDigest(array $first = []): WorkflowInterface
    {
        return $this->createWorkflow([
            'definition' => ['schema' => 5, 'entry' => array_key_first($first) ?? 's1', 'steps' => $first + ['s1' => [
                'type' => 'action',
                'action' => 'flow.log',
                'config' => ['message' => "{{ trigger.items | pluck: 'increment_id' | join: ', ' }}"],
                'next' => null,
            ]]],
            'aggregation' => ['mode' => 'window', 'window' => ['type' => 'interval', 'duration' => 'PT1H']],
        ]);
    }

    /**
     * @param string[] $incrementIds
     */
    private function dispatchOrders(WorkflowInterface $workflow, array $incrementIds): void
    {
        foreach (array_unique($incrementIds) as $incrementId) {
            // The fixture's own order has another ID
            $this->db()->insert($this->table('sales_order'), [
                'entity_id' => (int) $incrementId,
                'store_id' => 1,
                'increment_id' => 'digest-' . $incrementId,
            ]);
            $this->db()->insert($this->table('sales_order_payment'), ['parent_id' => (int) $incrementId, 'method' => 'checkmo']);
        }
        foreach ($incrementIds as $incrementId) {
            $this->om()->get(DispatcherInterface::class)->dispatch(
                (int) $workflow->getWorkflowId(),
                ['entity_id' => (int) $incrementId, 'increment_id' => $incrementId, 'store_id' => 1]
            );
        }
    }

    private function closeWindow(WorkflowInterface $workflow): void
    {
        $this->rewindTimestamp(
            'mageos_workflow_batch',
            'flush_due_at',
            $this->gmPast(60),
            'workflow_id',
            $workflow->getWorkflowId()
        );
        $this->om()->create(FlushBatches::class)->execute();
    }

    /**
     * @return int[]
     */
    private function executionIds(WorkflowInterface $workflow): array
    {
        return array_map('intval', $this->db()->fetchCol(
            $this->db()->select()->from($this->table('mageos_workflow_execution'), 'execution_id')
                ->where('workflow_id = ?', $workflow->getWorkflowId())
        ));
    }
}
