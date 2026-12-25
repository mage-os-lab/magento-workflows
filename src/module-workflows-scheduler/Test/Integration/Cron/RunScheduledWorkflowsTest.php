<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Integration\Cron;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\WorkflowFactory;
use MageOS\WorkflowsScheduler\Cron\RunScheduledWorkflows;
use MageOS\WorkflowsScheduler\Model\QueryRunner;
use MageOS\WorkflowsScheduler\Test\Integration\_files\RecordingQueryRunner;
use PHPUnit\Framework\TestCase;

/**
 * Planned runs, late crons and store time zones against real MySQL and the real
 * WorkflowIndex and WorkflowRepository. QueryRunner is a recording double, so a
 * run is observable without matching entities or a real dispatch.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class RunScheduledWorkflowsTest extends TestCase
{
    private const STATE_TABLE = 'mageos_workflow_schedule_state';

    private \Magento\Framework\ObjectManagerInterface $objectManager;
    private ResourceConnection $resource;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->resource = $this->objectManager->get(ResourceConnection::class);
    }

    public function testALateCronRunsWhatItMissedOnceAndGoesOnAsPlanned(): void
    {
        $runner = $this->configureRecordingRunner();
        $workflowId = (int) $this->createScheduleWorkflow('{"rules":[{"every":"day","at":"09:00"}]}', [])
            ->getWorkflowId();
        $cron = $this->objectManager->create(RunScheduledWorkflows::class);
        $planned = new \DateTimeImmutable(
            (string) $this->loadState($workflowId)['next_run_at'],
            new \DateTimeZone('UTC')
        );

        $cron->runDue($planned->modify('-1 second'));
        $this->assertSame(0, $runner->runCount(), 'Not due yet');

        $cron->runDue($planned->modify('+2 days +1 hour'));
        $cron->runDue($planned->modify('+2 days +1 hour'));
        $this->assertSame([$workflowId], $runner->runWorkflowIds(), 'Two missed runs become one');

        $cron->runDue($planned->modify('+3 days'));
        $this->assertSame(2, $runner->runCount(), 'The next one is on time again');
    }

    public function testSwitchingOffForgetsThePlan(): void
    {
        $this->configureRecordingRunner();
        $workflow = $this->createScheduleWorkflow('0 9 * * *', []);
        $this->assertNotNull($this->loadState((int) $workflow->getWorkflowId())['next_run_at']);

        $workflow->setStatus(WorkflowInterface::STATUS_DISABLED);
        $this->objectManager->get(WorkflowRepositoryInterface::class)->save($workflow);

        $this->assertNull($this->loadState((int) $workflow->getWorkflowId())['next_run_at']);
    }

    /**
     * A store with a broken time zone falls back to UTC instead of stopping the cron.
     *
     * @magentoConfigFixture default_store general/locale/timezone Not/AZone
     */
    public function testBrokenStoreTimezoneStillRuns(): void
    {
        $runner = $this->configureRecordingRunner();
        $this->createScheduleWorkflow('* * * * *', [1]);

        $this->objectManager->create(RunScheduledWorkflows::class)->runDue(new \DateTimeImmutable('+2 minutes'));

        $this->assertSame(1, $runner->runCount());
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/two_customers.php
     */
    public function testOneRunForAllRecords(): void
    {
        $workflow = $this->createScheduleWorkflow('* * * * *', [], 'customer', 'notify.admin', ['title' => 'Hello']);
        $connection = $this->resource->getConnection();
        $connection->update(
            $this->resource->getTableName('mageos_workflow'),
            ['aggregation' => '{"mode":"collected"}'],
            ['workflow_id = ?' => (int) $workflow->getWorkflowId()]
        );

        $this->objectManager->create(RunScheduledWorkflows::class)->runDue(new \DateTimeImmutable('+2 minutes'));

        $runs = $connection->fetchCol(
            $connection->select()
                ->from($this->resource->getTableName('mageos_workflow_execution'), 'context')
                ->where('workflow_id = ?', (int) $workflow->getWorkflowId())
        );
        $this->assertCount(1, $runs);
        $this->assertGreaterThanOrEqual(2, count(json_decode($runs[0], true)['trigger']['items']));
    }

    private function configureRecordingRunner(): RecordingQueryRunner
    {
        $this->objectManager->configure([
            'preferences' => [QueryRunner::class => RecordingQueryRunner::class],
        ]);
        /** @var RecordingQueryRunner $runner */
        $runner = $this->objectManager->get(QueryRunner::class);
        return $runner;
    }

    /**
     * @param int[] $websiteIds
     * @param array<string, string> $config
     */
    private function createScheduleWorkflow(
        string $triggerRef,
        array $websiteIds,
        string $entityType = 'sales_order',
        string $action = 'order.add_comment',
        array $config = ['comment' => 'scheduled']
    ): WorkflowInterface {
        $workflow = $this->objectManager->get(WorkflowFactory::class)->create();
        $workflow->setName('scheduler ' . $triggerRef);
        $workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
        $workflow->setTriggerType(WorkflowInterface::TRIGGER_TYPE_SCHEDULE);
        $workflow->setTriggerRef($triggerRef);
        $workflow->setEntityType($entityType);
        $workflow->setDefinition((string) json_encode([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => [
                    'type' => 'action',
                    'action' => $action,
                    'config' => $config,
                    'next' => null,
                ],
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if ($websiteIds !== []) {
            $workflow->setWebsiteIds($websiteIds);
        }

        return $this->objectManager->get(WorkflowRepositoryInterface::class)->save($workflow);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadState(int $workflowId): ?array
    {
        $connection = $this->resource->getConnection();
        $row = $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName(self::STATE_TABLE))
                ->where('workflow_id = ?', $workflowId)
        );
        return $row ?: null;
    }
}
