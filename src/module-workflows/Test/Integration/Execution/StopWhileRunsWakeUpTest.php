<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Execution;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\WorkflowRepository;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * ResumeSweeper has its own connection and claims a run while a merchant stops the workflow. MariaDB refuses to end
 * a run that changed since the transaction read something, so nobody could stop a workflow with many runs that are due.
 *
 * @magentoDbIsolation disabled
 */
class StopWhileRunsWakeUpTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private int $workflowId;
    private int $executionId;

    protected function setUp(): void
    {
        $definition = ['schema' => 5, 'entry' => 'hold', 'steps' => ['hold' => [
            'type' => 'delay', 'config' => ['duration' => 'PT1H', 'follow_changes' => true], 'next' => null,
        ]]];
        $this->workflowId = $this->insertWorkflowRow(['definition' => $definition]);
        $execution = $this->seedExecution($this->workflowId, json_encode($definition, JSON_THROW_ON_ERROR), 1, 1);
        $execution->setStatus(WorkflowExecutionInterface::STATUS_WAITING);
        $execution->setWaitingFor(WorkflowExecutionInterface::WAITING_FOR_PUBLISHED);
        $execution->save();
        $this->executionId = (int) $execution->getExecutionId();
    }

    protected function tearDown(): void
    {
        $this->db()->delete($this->table('mageos_workflow_execution'), ['workflow_id = ?' => $this->workflowId]);
        $this->db()->delete($this->table('mageos_workflow'), ['workflow_id = ?' => $this->workflowId]);
    }

    public function testTurningOffInTheAdminKeepsTheRunsForItself(): void
    {
        $repository = $this->repositoryThatIsInterrupted();
        $this->om()->create(WorkflowLifecycle::class, ['workflowRepository' => $repository])
            ->disable($this->workflowId);
        $this->assertStopped();
    }

    public function testTurningOffThroughTheApiKeepsTheRunsForItself(): void
    {
        $workflow = $this->reloadWorkflow($this->workflowId)->setStatus(WorkflowInterface::STATUS_DISABLED);
        $this->repositoryThatIsInterrupted()->save($workflow);
        $this->assertStopped();
    }

    public function testRenamingAnEnabledWorkflowDoesNotWaitForAnUnrelatedClaim(): void
    {
        $other = $this->om()->create(ResourceConnection::class)->getConnection();
        $timeout = (int) $this->db()->fetchOne('SELECT @@SESSION.innodb_lock_wait_timeout');
        $other->beginTransaction();
        try {
            $this->db()->query('SET SESSION innodb_lock_wait_timeout = 1');
            $other->fetchOne(
                $other->select()->from($this->table('mageos_workflow_execution'), 'execution_id')
                    ->where('execution_id = ?', $this->executionId)->forUpdate()
            );
            $workflow = $this->reloadWorkflow($this->workflowId)->setName('A new name');
            $this->om()->get(WorkflowRepository::class)->save($workflow);
            self::assertSame('A new name', $this->reloadWorkflow($this->workflowId)->getName());
        } finally {
            $other->rollBack();
            $this->db()->query('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }
    }

    private function assertStopped(): void
    {
        self::assertSame(WorkflowInterface::STATUS_DISABLED, $this->reloadWorkflow($this->workflowId)->getStatus());
        self::assertSame(
            WorkflowExecutionInterface::STATUS_CANCELLED,
            $this->reloadExecution($this->executionId)->getStatus()
        );
    }

    /**
     * Another process tries to claim the run right before the repository ends it
     */
    private function repositoryThatIsInterrupted(): WorkflowRepository
    {
        $real = $this->om()->get(RunControl::class);
        $other = $this->om()->create(ResourceConnection::class)->getConnection();
        self::assertNotSame($this->db(), $other);
        $other->query('SET SESSION innodb_lock_wait_timeout = 1');
        $control = $this->createMock(RunControl::class);
        $control->expects(self::once())->method('cancelFollowingDelays')->willReturnCallback(
            function (int $workflowId) use ($real, $other): void {
                self::assertFalse($this->claim($other), 'The run was still free for others');
                $real->cancelFollowingDelays($workflowId);
            }
        );
        return $this->om()->create(WorkflowRepository::class, ['runControl' => $control]);
    }

    private function claim(AdapterInterface $connection): bool
    {
        try {
            return $connection->update(
                $this->table('mageos_workflow_execution'),
                ['status' => WorkflowExecutionInterface::STATUS_PENDING],
                ['execution_id = ?' => $this->executionId]
            ) === 1;
        } catch (\Magento\Framework\DB\Adapter\LockWaitException) {
            return false;
        }
    }
}
