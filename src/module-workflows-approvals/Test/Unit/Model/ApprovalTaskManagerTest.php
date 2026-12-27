<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Model;

use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\ApprovalTaskManager;
use MageOS\WorkflowsApprovals\Model\Assignee;
use MageOS\WorkflowsApprovals\Model\GateConfigReader;
use MageOS\WorkflowsApprovals\Test\Unit\Stub\FakeApprovalAuthorization;
use MageOS\WorkflowsApprovals\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsApprovals\Test\Unit\Stub\InMemoryConnection;
use MageOS\WorkflowsApprovals\Test\Unit\Stub\FakeWorkflowExecutionRepository;
use MageOS\WorkflowsApprovals\Test\Unit\Stub\RecordingInboxMessages;
use MageOS\WorkflowsApprovals\Test\Unit\Stub\RecordingParkNotifier;
use PHPUnit\Framework\TestCase;

/**
 * The task-manager seam: idempotent create (including the duplicate-key re-park
 * path) and expire/orphan transitions that touch only 'open' rows.
 */
class ApprovalTaskManagerTest extends TestCase
{
    private InMemoryConnection $connection;
    private ApprovalTaskManager $manager;
    private RecordingInboxMessages $inbox;
    private RecordingParkNotifier $notifier;

    public function setUp(): void
    {
        $this->connection = new InMemoryConnection();
        $this->manager = new ApprovalTaskManager(
            new FakeResourceConnection($this->connection),
            $this->inbox = new RecordingInboxMessages(),
            new GateConfigReader(new FakeWorkflowExecutionRepository()),
            $this->notifier = new RecordingParkNotifier(),
            new Assignee(new FakeResourceConnection($this->connection), new FakeApprovalAuthorization(true))
        );
    }

    /**
     * @param array<string, string> $config
     */
    private function execution(int $executionId = 202, array $config = []): WorkflowExecutionStub
    {
        $execution = new WorkflowExecutionStub('exec-uuid', 55, 1);
        $execution->setExecutionId($executionId);
        $execution->setWorkflowId(7);
        $execution->setDefinitionSnapshot((string) json_encode(['schema' => 5, 'entry' => 'gate', 'steps' => ['gate' => [
            'type' => 'approval', 'config' => $config + ['title' => 'Approve me', 'timeout' => 'P3D'],
            'on_approved' => null, 'on_rejected' => null, 'on_timeout' => null,
        ]]]));
        $execution->setContext((string) json_encode([
            'trigger' => [],
            'steps' => [],
            'workflow' => ['entity_type' => 'sales_order'],
        ]));
        return $execution;
    }

    public function testCreateTaskInsertsOpenTaskWithDenormalizedRefs(): void
    {
        $uuid = $this->manager->createTask($this->execution(), 'gate', 'Approve me', 'Do it', '2026-07-08 00:00:00', 'sales_managers');

        $this->assertCount(1, $this->connection->approvals);
        $row = array_values($this->connection->approvals)[0];
        $this->assertSame($uuid, $row[ApprovalInterface::UUID]);
        $this->assertSame(ApprovalInterface::STATUS_OPEN, $row[ApprovalInterface::STATUS]);
        $this->assertSame('sales_order', $row[ApprovalInterface::ENTITY_TYPE]);
        $this->assertSame(55, $row[ApprovalInterface::ENTITY_ID]);
        $this->assertSame(7, $row[ApprovalInterface::WORKFLOW_ID]);
        $this->assertSame('2026-07-08 00:00:00', $row[ApprovalInterface::DUE_AT]);
        $this->assertSame('sales_managers', $row[ApprovalInterface::ASSIGNEE_ROLE]);
    }

    public function testCreateTaskIsIdempotentOnDuplicateKey(): void
    {
        $first = $this->manager->createTask($this->execution(), 'gate', 'T', '', '2026-07-08 00:00:00', null);
        // Redelivered park: same (execution_id, step_key) — the insert hits the
        // unique key and must re-attach to the existing task, not create a second.
        $second = $this->manager->createTask($this->execution(), 'gate', 'T', '', '2026-07-08 00:00:00', null);

        $this->assertSame($first, $second);
        $this->assertCount(1, $this->connection->approvals);
        $this->assertSame([$first], $this->notifier->told);
    }

    /**
     * Somebody canceled the run and continued it. Its old question can't be decided any more.
     */
    public function testAsksAgainWhenTheQuestionIsOver(): void
    {
        $uuid = $this->manager->createTask($this->execution(), 'gate', 'Old?', '', '2026-07-08 00:00:00', null);
        $this->manager->orphanTasks(202);
        $id = array_key_first($this->connection->approvals);
        $this->connection->approvals[$id]['decision_note'] = 'of the last time';

        $again = $this->manager->createTask($this->execution(), 'gate', 'New?', '', '2026-07-09 00:00:00', null);

        $this->assertSame([$uuid, $uuid], $this->notifier->told);
        $row = $this->connection->approvals[$id];
        $this->assertSame([$uuid, 1], [$again, count($this->connection->approvals)]);
        $this->assertSame(
            ['open', 'New?', '2026-07-09 00:00:00', null],
            [$row['status'], $row['title'], $row['due_at'], $row['decision_note']]
        );
    }

    public function testRemembersWhoDecidesAndWhenToAskAgain(): void
    {
        $this->connection->users = [['user_id' => '5', 'username' => 'anna']];
        $inThreeDays = gmdate('Y-m-d H:i:s', time() + 3 * 86400);
        $execution = $this->execution(202, ['assignee_user' => 'anna', 'remind_every' => 'P1D']);
        $this->manager->createTask($execution, 'gate', 'T', '', $inThreeDays, null);

        $row = array_values($this->connection->approvals)[0];
        $this->assertSame(['anna', 5], [$row['assignee_user'], $row['assignee_user_id']]);
        $this->assertTrue(abs(time() + 86400 - strtotime($row['remind_at'] . ' UTC')) <= 5);
    }

    public function testNobodyIsRemindedAfterTheTimeIsUp(): void
    {
        $inOneHour = gmdate('Y-m-d H:i:s', time() + 3600);
        $this->manager->createTask($this->execution(202, ['remind_every' => 'P1D']), 'gate', 'T', '', $inOneHour, null);

        $this->assertNull(array_values($this->connection->approvals)[0]['remind_at']);
    }

    public function testCreateTaskStoresNullInstructionsWhenEmpty(): void
    {
        $this->manager->createTask($this->execution(), 'gate', 'T', '', '2026-07-08 00:00:00', null);
        $row = array_values($this->connection->approvals)[0];
        $this->assertNull($row[ApprovalInterface::INSTRUCTIONS]);
    }

    public function testExpireTaskMarksOnlyOpenRow(): void
    {
        $openId = $this->connection->seedApproval([
            'uuid' => 'open-one', 'execution_id' => 202, 'step_key' => 'gate',
            'status' => ApprovalInterface::STATUS_OPEN,
        ]);
        $decidedId = $this->connection->seedApproval([
            'execution_id' => 202, 'step_key' => 'other', 'status' => ApprovalInterface::STATUS_APPROVED,
        ]);

        $this->manager->expireTask(202, 'gate');
        $this->assertSame(ApprovalInterface::STATUS_EXPIRED, $this->connection->approvals[$openId]['status']);

        // A different step already decided must be untouched by this expiry.
        $this->manager->expireTask(202, 'other');
        $this->assertSame(ApprovalInterface::STATUS_APPROVED, $this->connection->approvals[$decidedId]['status']);
        $this->assertSame(['open-one'], $this->inbox->read);
    }

    public function testOrphanTasksMarksOnlyOpenRows(): void
    {
        $openId = $this->connection->seedApproval([
            'uuid' => 'open-one', 'execution_id' => 202, 'step_key' => 'gate',
            'status' => ApprovalInterface::STATUS_OPEN,
        ]);
        $decidedId = $this->connection->seedApproval([
            'execution_id' => 202, 'step_key' => 'g2', 'status' => ApprovalInterface::STATUS_REJECTED,
        ]);

        $this->manager->orphanTasks(202);

        $this->assertSame(ApprovalInterface::STATUS_ORPHANED, $this->connection->approvals[$openId]['status']);
        $this->assertSame(ApprovalInterface::STATUS_REJECTED, $this->connection->approvals[$decidedId]['status']);
        $this->assertSame(['open-one'], $this->inbox->read);
    }
}
