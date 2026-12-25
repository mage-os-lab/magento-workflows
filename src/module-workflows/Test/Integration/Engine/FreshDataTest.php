<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Engine;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Cron\FlushBatches;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * What a run writes after a wait is what is in the shop then
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 * @magentoAppIsolation enabled
 */
class FreshDataTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const WAIT = ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => 'log'];

    public function testAStepAfterATimeSeesTheOrderAsItIsNow(): void
    {
        $id = $this->runUntilItWaits(['wait' => self::WAIT], ['comment' => 'Please hurry', 'from_status' => 'new']);
        $this->changeOrder(['status' => 'canceled', 'customer_email' => 'new@example.com', 'coupon_code' => null]);
        $this->goOn($id);

        $this->assertSame('Canceled new@example.com [] Please hurry new', $this->getLogged($id));
    }

    public function testSoDoesAStepAfterAnEvent(): void
    {
        $id = $this->runUntilItWaits(['wait' => [
            'type' => 'wait',
            'config' => ['event' => 'sales.order.updated', 'timeout' => 'PT4H'],
            'on_event' => 'log',
            'on_timeout' => null,
        ]], ['comment' => 'A', 'from_status' => 'B']);
        $this->changeOrder(['status' => 'complete']);
        $this->om()->get(DispatcherInterface::class)->resumeWaiting(
            $this->reloadExecution($id)->getWorkflowId(),
            'sales.order.updated',
            ['entity_id' => $this->getOrderId(), 'status' => 'processing']
        );
        $this->om()->get(ResumeConsumer::class)->process((string) $id);

        $this->assertSame('Complete customer@example.com [SUMMER] A B', $this->getLogged($id));
    }

    public function testARunThatIsTriedAgainSeesTheOrderAsItIsNow(): void
    {
        $id = $this->runUntilItWaits(['wait' => self::WAIT], ['comment' => 'A', 'from_status' => 'B']);
        $this->om()->get(RunControl::class)->cancel($id);
        $this->changeOrder(['status' => 'complete']);

        $this->om()->get(RunControl::class)->continue($id);
        $this->om()->get(ResumeConsumer::class)->process((string) $id);
        $this->assertSame('Complete customer@example.com [SUMMER] A B', $this->getLogged($id));
    }

    public function testFoundRecordsAreUpToDateAndDeletedOnesAreLeftOut(): void
    {
        foreach ([801 => 'A', 802 => 'B', 803 => 'C'] as $orderId => $number) {
            $this->insertOrder($orderId, 'fresh-' . $number);
        }
        $id = $this->runUntilItWaits([
            'find' => [
                'type' => 'action',
                'action' => 'data.find_orders',
                'config' => [
                    'conditions' => '{"conditions":[{"attribute":"increment_id","operator":"{}","value":"fresh-"}]}',
                    'direction' => 'asc',
                ],
                'next' => 'wait',
            ],
            'wait' => ['next' => 'loop'] + self::WAIT,
            'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'each', 'next' => 'log'],
            'each' => [
                'type' => 'action',
                'action' => 'flow.log',
                'config' => ['message' => '{{ item.increment_id }} {{ item.status }}'],
                'next' => null,
            ],
        ], [], "{{ steps.find.items | pluck: 'status' | join: ',' }}");
        $this->db()->update($this->table('sales_order'), ['status' => 'complete'], ['entity_id = ?' => 801]);
        $this->db()->delete($this->table('sales_order'), ['entity_id = ?' => 802]);
        $this->goOn($id);

        $this->assertSame('complete,pending', $this->getLogged($id));
        $this->assertSame(['fresh-A Complete', 'fresh-C Pending'], array_map(
            static fn (array $row): string => json_decode((string) $row['input'], true)['message'],
            array_values(array_filter(
                $this->stepRows($id),
                static fn (array $row): bool => $row['step_key'] === 'each'
            ))
        ));
    }

    public function testADigestShowsItsRecordsAsTheyAreWhenItStarts(): void
    {
        $workflow = $this->createWorkflow([
            'conditions' => $this->orderCondition('status', '==', 'pending'),
            'definition' => ['schema' => 5, 'entry' => 'log', 'steps' => ['log' => [
                'type' => 'action',
                'action' => 'flow.log',
                'config' => ['message' => "{{ trigger.count }}: {{ trigger.items | pluck: 'status' | join: ',' }}"],
                'next' => null,
            ]]],
            'aggregation' => ['mode' => 'window', 'window' => ['type' => 'interval', 'duration' => 'PT1H']],
        ]);
        foreach ([811, 812, 813] as $orderId) {
            $this->insertOrder($orderId, 'digest-' . $orderId);
            $this->om()->get(DispatcherInterface::class)->dispatch(
                (int) $workflow->getWorkflowId(),
                ['entity_id' => $orderId, 'store_id' => 1, 'status' => 'pending']
            );
        }
        $this->db()->update($this->table('sales_order'), ['status' => 'complete'], ['entity_id = ?' => 811]);
        $this->db()->delete($this->table('sales_order'), ['entity_id = ?' => 812]);
        $this->rewindTimestamp(
            'mageos_workflow_batch',
            'flush_due_at',
            $this->gmPast(60),
            'workflow_id',
            $workflow->getWorkflowId()
        );
        $this->om()->create(FlushBatches::class)->execute();
        $id = (int) $this->db()->fetchOne(
            $this->db()->select()->from($this->table('mageos_workflow_execution'), 'execution_id')
                ->where('workflow_id = ?', $workflow->getWorkflowId())
        );
        $this->om()->get(ExecuteConsumer::class)->process((string) $id);

        $this->assertSame('2: complete,pending', $this->getLogged($id));
    }

    /**
     * Start a run that waits, and writes a log entry in the end
     *
     * @param array<string, array<string, mixed>> $steps
     * @param array<string, mixed> $event
     */
    private function runUntilItWaits(array $steps, array $event, ?string $text = null): int
    {
        $this->changeOrder([
            'status' => 'pending',
            'customer_email' => 'customer@example.com',
            'coupon_code' => 'SUMMER',
        ]);
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 5,
            'entry' => array_key_first($steps),
            'steps' => $steps + ['log' => ['type' => 'action', 'action' => 'flow.log', 'config' => [
                'message' => $text ?? '{{ trigger.status }} {{ trigger.customer_email }} [{{ trigger.coupon_code }}]'
                    . ' {{ trigger.comment }} {{ trigger.from_status }}',
            ], 'next' => null]],
        ]]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            $this->getOrderId(),
            1,
            ['entity_id' => $this->getOrderId(), 'store_id' => 1, 'status' => 'pending', 'coupon_code' => 'SUMMER']
                + $event
        );
        $id = (int) $execution->getExecutionId();
        $this->om()->get(ExecuteConsumer::class)->process((string) $id);
        $this->assertSame(WorkflowExecutionInterface::STATUS_WAITING, $this->reloadExecution($id)->getStatus());

        return $id;
    }

    private function goOn(int $id): void
    {
        $this->endWait($id);
        $this->om()->get(ResumeConsumer::class)->process((string) $id);
        $this->assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->reloadExecution($id)->getStatus());
    }

    private function getLogged(int $id): ?string
    {
        foreach ($this->stepRows($id) as $row) {
            if ($row['step_key'] === 'log') {
                return json_decode((string) $row['input'], true)['message'] ?? null;
            }
        }
        return null;
    }

    private function getOrderId(): int
    {
        return (int) $this->seededOrder()->getId();
    }

    /**
     * @param array<string, mixed> $data
     */
    private function changeOrder(array $data): void
    {
        $this->db()->update($this->table('sales_order'), $data, ['entity_id = ?' => $this->getOrderId()]);
    }

    private function insertOrder(int $id, string $number): void
    {
        $this->db()->insert($this->table('sales_order'), [
            'entity_id' => $id,
            'state' => 'new',
            'status' => 'pending',
            'store_id' => 1,
            'increment_id' => $number,
        ]);
        $this->db()->insert($this->table('sales_order_payment'), ['parent_id' => $id, 'method' => 'checkmo']);
    }
}
