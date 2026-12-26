<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Integration\Model;

use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsScheduler\Model\QueryRunner;
use PHPUnit\Framework\TestCase;

/**
 * What a planned workflow knows about its records, with everything wired by Magento
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 * @magentoAppIsolation enabled
 */
class QueryRunnerTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testARunPerRecordKnowsTheSameAsARunOfAnEvent(): void
    {
        $workflow = $this->createScheduled(
            "{{ trigger.increment_id }} {{ trigger.items | pluck: 'sku' | join: ',' }} {{ trigger.payment.method }}"
        );

        $this->om()->create(QueryRunner::class)->run($workflow, null);

        $executions = $this->executions($workflow);
        $this->assertCount(1, $executions);
        // The core sales fixture uses checkmo even on Minimal, where OfflinePayments is absent.
        $method = $this->om()->get(ModuleManager::class)->isEnabled('Magento_OfflinePayments')
            ? 'Check / Money order'
            : 'checkmo';
        $this->assertSame('100000001 simple ' . $method, $this->messageOf((int) $executions[0]['execution_id']));
    }

    public function testADigestIsOneRunForAllRecords(): void
    {
        $workflow = $this->createScheduled(
            "{{ trigger.count }}: {{ trigger.items | pluck: 'increment_id' | join: ', ' }}",
            ['mode' => 'collected']
        );

        $this->om()->create(QueryRunner::class)->run($workflow, null);

        $executions = $this->executions($workflow);
        $this->assertCount(1, $executions);
        $this->assertSame('0', (string) $executions[0]['entity_id']);
        $this->assertSame('1: 100000001', $this->messageOf((int) $executions[0]['execution_id']));
    }

    /**
     * @param array<string, mixed>|null $aggregation
     */
    private function createScheduled(string $message, ?array $aggregation = null): WorkflowInterface
    {
        return $this->createWorkflow([
            'triggerType' => WorkflowInterface::TRIGGER_TYPE_SCHEDULE,
            'triggerRef' => '0 9 * * *',
            'definition' => ['schema' => 5, 'entry' => 's1', 'steps' => ['s1' => [
                'type' => 'action',
                'action' => 'flow.log',
                'config' => ['message' => $message],
                'next' => null,
            ]]],
            'aggregation' => $aggregation,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function executions(WorkflowInterface $workflow): array
    {
        return $this->db()->fetchAll(
            $this->db()->select()->from($this->table('mageos_workflow_execution'))
                ->where('workflow_id = ?', $workflow->getWorkflowId())
        );
    }

    private function messageOf(int $executionId): string
    {
        $this->om()->get(ExecuteConsumer::class)->process((string) $executionId);

        return json_decode((string) $this->stepRows($executionId)[0]['input'], true)['message'];
    }
}
