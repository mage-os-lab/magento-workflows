<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Integration\Service;

use MageOS\AsyncEvents\Model\Adapter\BatchDataMapper\AsyncEventLogMapper;
use MageOS\AsyncEvents\Service\AsyncEvent\EventDispatcher;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Async Events keeps a log of every event it delivered and puts that log into the
 * search index. For workflows it only gets IDs and the name of the event, never the
 * order or customer: runs are cleaned up and anonymized, that log is not.
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class EventLogTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testNoDataOfTheRecordEndsUpInTheLogOrTheSearchIndex(): void
    {
        $order = $this->seededOrder();
        $workflow = $this->createWorkflow([
            'status' => WorkflowInterface::STATUS_ENABLED,
            'definition' => ['schema' => 1, 'entry' => 's', 'steps' => [
                's' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'Hi'], 'next' => null],
            ]],
        ]);

        $this->om()->create(EventDispatcher::class)->dispatch('sales.order.created', [
            'entity_id' => (int) $order->getId(),
            'customer_email' => 'jane.doe@example.com',
            'billing_address' => ['telephone' => '555-12345'],
        ]);

        $runs = $this->db()->fetchAll(
            $this->db()->select()->from($this->table('mageos_workflow_execution'))
                ->where('workflow_id = ?', $workflow->getWorkflowId())
        );
        self::assertCount(1, $runs);
        self::assertStringContainsString('jane.doe@example.com', $runs[0]['context'], 'The run itself knows the data');

        $log = $this->db()->fetchAll(
            $this->db()->select()
                ->from(['log' => $this->table('async_event_subscriber_log')])
                ->join(['s' => $this->table('async_event_subscriber')], 's.subscription_id = log.subscription_id', ['event_name'])
                ->where('s.recipient_url = ?', 'workflow:' . $workflow->getWorkflowId())
        );
        self::assertCount(1, $log);
        self::assertSame(['event_name' => 'sales.order.created'], json_decode($log[0]['serialized_data'], true));
        self::assertSame(
            ['status', 'workflow_id', 'execution_id', 'execution_uuid'],
            array_keys(json_decode($log[0]['response_data'], true))
        );

        $indexed = $this->om()->create(AsyncEventLogMapper::class)->map([1 => $log[0]], 0);
        self::assertStringNotContainsString('jane.doe', (string) json_encode($indexed));
        self::assertStringNotContainsString('555-12345', (string) json_encode($indexed));
    }
}
