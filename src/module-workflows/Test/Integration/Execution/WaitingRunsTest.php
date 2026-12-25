<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Execution;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Model\ResourceModel\RunStatistics;
use MageOS\Workflows\Setup\Patch\Data\FillWaitingFor;
use MageOS\Workflows\Test\Integration\_files\ProgrammableAction;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Runs say what they wait for, and one that waits after an error can go on right away
 * with the repaired workflow.
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class WaitingRunsTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private Executor $executor;

    protected function setUp(): void
    {
        $action = $this->om()->create(ProgrammableAction::class);
        $this->executor = $this->om()->create(Executor::class, [
            'actionPool' => $this->actionPoolWith(['order.add_comment' => $action]),
        ]);
    }

    public function testARunSaysWhatItWaitsFor(): void
    {
        $steps = [
            'time' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => null],
            'event' => [
                'type' => 'wait',
                'config' => ['event' => 'sales.order.paid', 'timeout' => 'P1D'],
                'on_event' => null,
                'on_timeout' => null,
            ],
            'retry' => self::action('fail_retryable'),
        ];
        foreach ($steps as $expected => $step) {
            $this->assertWaitsFor($expected, $step);
        }
    }

    /**
     * @param array<string, mixed> $step
     */
    private function assertWaitsFor(string $expected, array $step): void
    {
        $executionId = $this->startRun($step);

        $run = $this->reloadExecution($executionId);
        self::assertSame(WorkflowExecutionInterface::STATUS_WAITING, $run->getStatus());
        self::assertSame($expected, $run->getWaitingFor());

        // The same for runs from before the column
        $this->db()->update($this->table('mageos_workflow_execution'), ['waiting_for' => null]);
        $this->om()->create(FillWaitingFor::class)->apply();
        self::assertSame($expected, $this->reloadExecution($executionId)->getWaitingFor());

        $this->om()->get(RunControl::class)->cancel($executionId);
        self::assertNull($this->reloadExecution($executionId)->getData('waiting_for'));
    }

    public function testARunThatWaitsAfterAnErrorIsAProblemAndGoesOnWithTheRepairedStep(): void
    {
        $executionId = $this->startRun(self::action('fail_retryable'));
        $run = $this->reloadExecution($executionId);
        $workflowId = $run->getWorkflowId();
        self::assertSame(1, $this->om()->create(RunStatistics::class)->get([$workflowId])[$workflowId]['retrying']);
        $control = $this->om()->get(RunControl::class);
        self::assertSame(['going' => 0, 'retrying' => 1], $control->countOpen($workflowId));

        $workflow = $this->reloadWorkflow($workflowId);
        $workflow->setDefinition((string) json_encode($this->definition(self::action('success'))));
        $workflow->setStatus(WorkflowInterface::STATUS_DISABLED);
        $this->om()->get(\MageOS\Workflows\Api\WorkflowRepositoryInterface::class)->save($workflow);

        self::assertSame(
            ['started' => 1, 'refused' => [], 'isLimited' => false],
            $control->continueAll($workflowId)
        );
        self::assertSame(['started' => 0, 'refused' => [], 'isLimited' => false], $control->continueAll($workflowId));
        $this->om()->create(ResumeConsumer::class, [
            'executor' => $this->executor,
            'retryLater' => $this->om()->create(RetryLater::class, ['executor' => $this->executor]),
        ])->process((string) $executionId);

        $run = $this->reloadExecution($executionId);
        self::assertSame(WorkflowExecutionInterface::STATUS_COMPLETE, $run->getStatus());
        self::assertNull($run->getWaitingFor());
        self::assertSame(2, $run->getWorkflowVersion());
        self::assertSame(['going' => 0, 'retrying' => 0], $control->countOpen($workflowId));
    }

    public function testRunsOfAnOlderVersionAreCanceledWithoutTheNewOnes(): void
    {
        $executionId = $this->startRun(self::action('fail_retryable'));
        $workflowId = $this->reloadExecution($executionId)->getWorkflowId();
        $control = $this->om()->get(RunControl::class);

        self::assertSame(0, $control->cancelAll($workflowId, null, 1));
        self::assertSame(1, $control->cancelAll($workflowId, null, 2));
        self::assertSame(
            WorkflowExecutionInterface::STATUS_CANCELLED,
            $this->reloadExecution($executionId)->getStatus()
        );
    }

    public function testFailedRunsOnlyGoOnIfAsked(): void
    {
        $executionId = $this->startRun(self::action('fail_terminal'));
        $workflowId = $this->reloadExecution($executionId)->getWorkflowId();
        $control = $this->om()->get(RunControl::class);

        self::assertSame(0, $control->continueAll($workflowId)['started']);
        $this->rewindTimestamp(
            'mageos_workflow_execution',
            'triggered_at',
            $this->gmPast(8 * 86400),
            'execution_id',
            $executionId
        );
        self::assertSame(0, $control->continueAll($workflowId, true)['started']);
        $this->rewindTimestamp(
            'mageos_workflow_execution',
            'triggered_at',
            $this->gmPast(6 * 86400),
            'execution_id',
            $executionId
        );
        $failed = ['going' => 0, 'retrying' => 0, 'failed' => 1];
        self::assertSame($failed, $control->countUnfinished($workflowId));
        self::assertSame(1, $control->continueAll($workflowId, true)['started']);
        self::assertSame(['going' => 1, 'failed' => 0], array_diff_key(
            $control->countUnfinished($workflowId),
            ['retrying' => 0]
        ));
    }

    public function testAFailedRunThatWasStartedOverIsDealtWith(): void
    {
        $executionId = $this->startRun(self::action('fail_terminal'));
        $workflowId = $this->reloadExecution($executionId)->getWorkflowId();
        $control = $this->om()->get(RunControl::class);
        self::assertSame(1, $control->countUnfinished($workflowId)['failed']);

        $control->retry($executionId);

        self::assertSame(0, $control->countUnfinished($workflowId)['failed']);
        self::assertSame(['started' => 0, 'refused' => [], 'isLimited' => false], $control->continueAll($workflowId, true));
    }

    /**
     * @param array<string, mixed> $step
     */
    private function startRun(array $step): int
    {
        $workflow = $this->createWorkflow(['definition' => $this->definition($step)]);
        $executionId = (int) $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            (int) $this->seededOrder()->getId(),
            1
        )->getExecutionId();
        $this->om()->create(ExecuteConsumer::class, [
            'executor' => $this->executor,
            'retryLater' => $this->om()->create(RetryLater::class, ['executor' => $this->executor]),
        ])->process((string) $executionId);

        return $executionId;
    }

    /**
     * @param array<string, mixed> $step
     * @return array<string, mixed>
     */
    private function definition(array $step): array
    {
        return ['schema' => 2, 'entry' => 's1', 'steps' => ['s1' => $step]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function action(string $outcome): array
    {
        return [
            'type' => 'action',
            'action' => 'order.add_comment',
            'config' => ['comment' => 'x', '__outcome' => $outcome],
            'next' => null,
        ];
    }
}
