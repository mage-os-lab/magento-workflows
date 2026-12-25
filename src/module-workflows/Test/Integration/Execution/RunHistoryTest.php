<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Execution;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Cron\PruneExecutions;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Model\Lifecycle\WorkflowHistory;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Model\ResourceModel\DeletedWorkflows;
use MageOS\Workflows\Test\Integration\_files\ProgrammableAction;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * What happened to runs and workflows stays known: attempts that failed, who continued or
 * cancelled a run or switched a workflow, and the runs of a deleted workflow.
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class RunHistoryTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private Executor $executor;

    private RetryLater $retryLater;

    protected function setUp(): void
    {
        $this->executor = $this->om()->create(Executor::class, [
            'actionPool' => $this->actionPoolWith([
                'order.add_comment' => $this->om()->create(ProgrammableAction::class),
            ]),
        ]);
        $this->retryLater = $this->om()->create(RetryLater::class, ['executor' => $this->executor]);
    }

    public function testKeepsEveryFailedAttemptAndWhoContinued(): void
    {
        $executionId = $this->startRun('fail_retryable');
        $control = $this->om()->get(RunControl::class);
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            self::assertCount($attempt, $this->history($executionId));
            if ($attempt < 4) {
                $this->endWait($executionId);
                $this->resume($executionId);
            }
        }
        self::assertSame(WorkflowExecutionInterface::STATUS_FAILED, $this->reloadExecution($executionId)->getStatus());

        $control->continue($executionId);
        $this->resume($executionId);
        $control->cancel($executionId);

        $error = 'programmed retryable failure';
        self::assertSame([
            ['failed', 's1', $error, null],
            ['failed', 's1', $error, null],
            ['failed', 's1', $error, null],
            ['failed', 's1', $error, null],
            ['continued', 's1', null, 'System'],
            ['failed', 's1', $error, null],
            ['cancelled', null, null, 'System'],
        ], $this->history($executionId));
    }

    public function testTheFirstProblemIsToldWhileTheStepIsStillTriedAgain(): void
    {
        $executionId = $this->startRun('fail_retryable');
        $workflowId = $this->reloadExecution($executionId)->getWorkflowId();
        $this->startRun('fail_retryable', $workflowId);
        self::assertSame(1, $this->countMessages('%is being tried again since%'), 'Once for both runs');
        self::assertSame(0, $this->countMessages('A run failed.%'));

        for ($attempt = 1; $attempt < 4; $attempt++) {
            $this->endWait($executionId);
            $this->resume($executionId);
        }

        self::assertSame(1, $this->countMessages('%is being tried again since%'));
        self::assertSame(1, $this->countMessages('A run failed.%'), 'That it failed for good is news');
    }

    public function testRunsOutliveTheirWorkflowUntilTheyAreCleanedUp(): void
    {
        $done = $this->startRun('success');
        $workflowId = $this->reloadExecution($done)->getWorkflowId();
        $waiting = $this->startRun('fail_retryable', $workflowId);
        $repository = $this->om()->get(WorkflowRepositoryInterface::class);
        $name = $repository->getById($workflowId)->getName();

        $repository->deleteById($workflowId);

        self::assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $this->reloadExecution($done)->getStatus());
        self::assertSame(
            WorkflowExecutionInterface::STATUS_CANCELLED,
            $this->reloadExecution($waiting)->getStatus()
        );
        self::assertSame(['cancelled', null, 'The workflow was deleted.', 'System'], $this->history($waiting)[1]);
        $deleted = $this->om()->get(DeletedWorkflows::class);
        self::assertSame([$workflowId => $name . ' (deleted)'], $deleted->getLabels([$workflowId]));

        $cron = $this->om()->create(PruneExecutions::class);
        $cron->execute();
        self::assertArrayHasKey($workflowId, $deleted->getLabels());
        $this->db()->update(
            $this->table('mageos_workflow_execution'),
            ['completed_at' => $this->gmPast(100 * 86400)],
            ['workflow_id = ?' => $workflowId]
        );
        $cron->execute();
        self::assertArrayNotHasKey($workflowId, $deleted->getLabels());
        self::assertSame([], $this->om()->create(RunHistory::class)->get([$done, $waiting]));
    }

    public function testKnowsWhoTurnedAWorkflowOnAndOff(): void
    {
        $workflow = $this->createWorkflow(['definition' => $this->definition('success')]);
        $workflowId = (int) $workflow->getWorkflowId();
        $repository = $this->om()->get(WorkflowRepositoryInterface::class);
        foreach ([WorkflowInterface::STATUS_SUSPENDED, WorkflowInterface::STATUS_DISABLED] as $status) {
            $workflow = $repository->getById($workflowId);
            $workflow->setStatus($status);
            $repository->save($workflow);
        }
        $repository->save($repository->getById($workflowId)->setName('Renamed'));

        $events = $this->om()->create(WorkflowHistory::class)->get($workflowId);
        self::assertSame(['disabled', 'paused', 'enabled'], array_column($events, 'type'));
        self::assertSame(['System'], array_values(array_unique(array_column($events, 'author'))));
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $events[0]['at']);
    }

    /**
     * @return array<int, array{0: string, 1: ?string, 2: ?string, 3: ?string}>
     */
    private function history(int $executionId): array
    {
        return array_map(
            static fn (array $event): array => [
                $event['type'], $event['step_key'], $event['message'], $event['author'],
            ],
            $this->om()->create(RunHistory::class)->get([$executionId])[$executionId] ?? []
        );
    }

    private function startRun(string $outcome, ?int $workflowId = null): int
    {
        $definition = $this->definition($outcome);
        $executionId = (int) $this->seedExecution(
            $workflowId ?? (int) $this->createWorkflow(['definition' => $definition])->getWorkflowId(),
            (string) json_encode($definition),
            (int) $this->seededOrder()->getId(),
            1
        )->getExecutionId();
        $this->om()->create(ExecuteConsumer::class, [
            'executor' => $this->executor,
            'retryLater' => $this->retryLater,
        ])->process((string) $executionId);

        return $executionId;
    }

    private function resume(int $executionId): void
    {
        $this->om()->create(ResumeConsumer::class, [
            'executor' => $this->executor,
            'retryLater' => $this->retryLater,
        ])->process((string) $executionId);
    }

    /**
     * @return array<string, mixed>
     */
    private function definition(string $outcome): array
    {
        return ['schema' => 1, 'entry' => 's1', 'steps' => ['s1' => [
            'type' => 'action',
            'action' => 'order.add_comment',
            'config' => ['comment' => 'x', '__outcome' => $outcome],
            'next' => null,
        ]]];
    }

    private function countMessages(string $text): int
    {
        return (int) $this->db()->fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table('adminnotification_inbox') . ' WHERE description LIKE ?',
            [$text]
        );
    }
}
