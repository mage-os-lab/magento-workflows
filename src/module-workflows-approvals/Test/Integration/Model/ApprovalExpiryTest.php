<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Integration\Model;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Cron\ReconcileApprovals;
use MageOS\WorkflowsApprovals\Test\Integration\_files\ApprovalTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * The cron job that closes approvals nobody waits for any more. It looks at where
 * the run is and not at the clock: when the time is up, ResumeConsumer closes the
 * approval, see ApprovalLifecycleTest::testTimeoutExpiresTaskAndRoutesOnTimeout.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ApprovalExpiryTest extends TestCase
{
    use ApprovalTestTrait;

    private function reconcile(): void
    {
        $this->om()->get(ReconcileApprovals::class)->execute();
    }

    /**
     * Seed a bare execution row pinned to a stop-step gate snapshot; return its id.
     */
    private function seedGateExecution(): array
    {
        $workflow = $this->createWorkflow([
            'name' => 'reconcile gate ' . uniqid('', true),
            'definition' => $this->approvalDefinition(),
        ]);
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            4242,
            1
        );
        return [(int) $workflow->getWorkflowId(), (int) $execution->getExecutionId()];
    }

    public function testTerminalExecutionOrphansOpenTask(): void
    {
        [$workflowId, $executionId] = $this->seedGateExecution();
        $this->insertOpenTask($executionId, 'gate', $workflowId);
        // The execution failed by some path other than a decision/timeout.
        $this->setExecutionState($executionId, WorkflowExecutionInterface::STATUS_FAILED, 'gate');

        $this->reconcile();

        $this->assertSame(
            ApprovalInterface::STATUS_ORPHANED,
            $this->taskStatus($executionId),
            'An open task on a terminal execution is orphaned'
        );
    }

    public function testLiveExecutionPastTheGateExpiresOpenTask(): void
    {
        [$workflowId, $executionId] = $this->seedGateExecution();
        $this->insertOpenTask($executionId, 'gate', $workflowId);
        // The execution is live but has demonstrably walked past the gate: the
        // best-effort expireTask in the consumer must have missed it.
        $this->setExecutionState($executionId, WorkflowExecutionInterface::STATUS_RUNNING, 'approved_end');

        $this->reconcile();

        $this->assertSame(
            ApprovalInterface::STATUS_EXPIRED,
            $this->taskStatus($executionId),
            'An open task whose execution walked off the gate is expired'
        );
    }

    public function testTaskStillParkedOnItsGateIsNeverTouched(): void
    {
        [$workflowId, $executionId] = $this->seedGateExecution();
        $this->insertOpenTask($executionId, 'gate', $workflowId);
        // The gate is genuinely parked: waiting, current_step still ON the gate.
        $this->setExecutionState($executionId, WorkflowExecutionInterface::STATUS_WAITING, 'gate');
        // The time is up, but closing it then isn't the job of this cron
        $this->rewindTimestamp(
            'mageos_workflow_approval',
            ApprovalInterface::DUE_AT,
            $this->gmPast(86400),
            'execution_id',
            $executionId
        );

        $this->reconcile();

        $this->assertSame(
            ApprovalInterface::STATUS_OPEN,
            $this->taskStatus($executionId),
            'A gate still parked on its own step is left open regardless of the SLA clock'
        );
    }

    public function testApprovalOfAStepThatJustStartsIsNeverTouched(): void
    {
        [$workflowId, $executionId] = $this->seedGateExecution();
        $this->insertOpenTask($executionId, 'gate', $workflowId);
        // The approval is there before the run is "waiting"
        $this->setExecutionState($executionId, WorkflowExecutionInterface::STATUS_RUNNING, 'gate');

        $this->reconcile();

        $this->assertSame(ApprovalInterface::STATUS_OPEN, $this->taskStatus($executionId));
    }

    public function testManyOpenApprovalsDontHideTheOneToClose(): void
    {
        [$workflowId, $executionId] = $this->seedGateExecution();
        $this->setExecutionState($executionId, WorkflowExecutionInterface::STATUS_WAITING, 'gate');
        $waiting = $this->db()->fetchRow(
            $this->db()->select()
                ->from($this->table('mageos_workflow_execution'))
                ->where('execution_id = ?', $executionId)
        );
        $executions = $approvals = [];
        for ($id = $executionId + 1; $id <= $executionId + 500; $id++) {
            $executions[] = ['execution_id' => $id, 'uuid' => $this->uuid()] + $waiting;
            $approvals[] = [
                'uuid' => $this->uuid(),
                'execution_id' => $id,
                'step_key' => 'gate',
                'workflow_id' => $workflowId,
                'entity_type' => 'sales_order',
                'entity_id' => 4242,
                'title' => 'Still open',
            ];
        }
        $this->db()->insertMultiple($this->table('mageos_workflow_execution'), $executions);
        $this->db()->insertMultiple($this->table('mageos_workflow_approval'), $approvals);
        [$workflowId, $executionId] = $this->seedGateExecution();
        $this->insertOpenTask($executionId, 'gate', $workflowId);
        $this->setExecutionState($executionId, WorkflowExecutionInterface::STATUS_FAILED, 'gate');

        $this->reconcile();

        $this->assertSame(ApprovalInterface::STATUS_ORPHANED, $this->taskStatus($executionId));
    }

    public function testDecidedTaskIsNotRevertedByReconciliation(): void
    {
        [$workflowId, $executionId] = $this->seedGateExecution();
        $uuid = $this->insertOpenTask($executionId, 'gate', $workflowId);
        // The task already claimed approved; its execution then reached terminal.
        $this->db()->update(
            $this->table('mageos_workflow_approval'),
            [ApprovalInterface::STATUS => ApprovalInterface::STATUS_APPROVED],
            ['uuid = ?' => $uuid]
        );
        $this->setExecutionState($executionId, WorkflowExecutionInterface::STATUS_COMPLETE, null);

        $this->reconcile();

        $this->assertSame(
            ApprovalInterface::STATUS_APPROVED,
            $this->taskStatus($executionId),
            'The status=open guard keeps a decided task from being orphaned/expired'
        );
    }
}
