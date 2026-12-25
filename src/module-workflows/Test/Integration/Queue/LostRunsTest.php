<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Queue;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\LostRuns;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Test\Integration\_files\RecordingPublisher;
use MageOS\Workflows\Test\Integration\_files\ThrowingPublisher;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Runs whose queue message got lost: sent again for a day, less and less often,
 * then left to the merchant. A copy of a message never does anything twice.
 *
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class LostRunsTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const EXECUTE = 'mageos.workflow.execute';
    private const RESUME = 'mageos.workflow.resume';

    private RecordingPublisher $publisher;

    private LostRuns $lostRuns;

    private int $workflowId;

    private string $definition;

    protected function setUp(): void
    {
        $this->db()->delete($this->table('mageos_workflow_execution'));
        $this->publisher = new RecordingPublisher();
        $this->lostRuns = $this->om()->create(LostRuns::class, ['publisher' => $this->publisher]);
        $comment = static fn (string $text, ?string $next): array => [
            'type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => $text], 'next' => $next,
        ];
        $workflow = $this->createWorkflow([
            'status' => WorkflowInterface::STATUS_SHADOW,
            'definition' => ['schema' => 1, 'entry' => 's1', 'steps' => [
                's1' => $comment('before', 'd1'),
                'd1' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => 's2'],
                's2' => $comment('between', 'd2'),
                'd2' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => null],
            ]],
        ]);
        $this->workflowId = (int) $workflow->getWorkflowId();
        $this->definition = $workflow->getDefinition();
    }

    public function testSendsRecentRunsAgainLessAndLessOften(): void
    {
        $this->pendingSince(300);
        $lost = $this->pendingSince(900);
        $this->pendingSince(90000);

        $this->lostRuns->deliverAgain();
        $this->lostRuns->deliverAgain();
        self::assertSame([(string) $lost], $this->publisher->messagesFor(self::EXECUTE));

        // It was sent after 15 minutes, so the next time is after 30
        $this->set($lost, ['queued_at' => $this->gmPast(1700), 'redelivered_at' => $this->gmPast(800)]);
        $this->lostRuns->deliverAgain();
        self::assertSame(1, $this->publisher->count());

        $this->set($lost, ['queued_at' => $this->gmPast(1810), 'redelivered_at' => $this->gmPast(910)]);
        $this->lostRuns->deliverAgain();
        self::assertSame(2, $this->publisher->count());
    }

    public function testARunFromBeforeTheColumnCountsFromItsTrigger(): void
    {
        $recent = $this->pendingSince(0);
        $this->set($recent, ['queued_at' => null, 'triggered_at' => $this->gmPast(3600)]);
        $old = $this->pendingSince(0);
        $this->set($old, ['queued_at' => null, 'triggered_at' => $this->gmPast(90000)]);

        $this->lostRuns->deliverAgain();

        self::assertSame([(string) $recent], $this->publisher->messagesFor(self::EXECUTE));
        self::assertSame(1, $this->lostRuns->countOld());
        self::assertSame((string) $old, $this->lostRuns->getOld(10)[0]['execution_id']);
    }

    public function testTheOldestComesFirstWhateverItsId(): void
    {
        $times = [];
        foreach ([900, 1200, 90000, 95000] as $secondsAgo) {
            $times[$secondsAgo] = (string) $this->pendingSince($secondsAgo);
        }

        $this->lostRuns->deliverAgain();

        self::assertSame([$times[1200], $times[900]], $this->publisher->messagesFor(self::EXECUTE));
        self::assertSame([$times[95000], $times[90000]], array_column($this->lostRuns->getOld(10), 'execution_id'));
    }

    public function testAnOldRunStartsOnlyWhenSomeoneWantsIt(): void
    {
        $old = $this->pendingSince(90000);
        $recent = $this->pendingSince(900);

        self::assertFalse($this->lostRuns->start($recent));
        self::assertTrue($this->lostRuns->start($old));
        self::assertFalse($this->lostRuns->start($old), 'A second click does nothing');
        self::assertSame([(string) $old], $this->publisher->messagesFor(self::EXECUTE));
        self::assertSame(0, $this->lostRuns->countOld());
    }

    public function testNothingIsForgottenWhileTheQueueIsDown(): void
    {
        $lost = $this->pendingSince(900);
        $old = $this->pendingSince(90000);
        $broken = $this->om()->create(LostRuns::class, ['publisher' => new ThrowingPublisher()]);

        $broken->deliverAgain();
        try {
            $broken->start($old);
            self::fail('The merchant has to know');
        } catch (\RuntimeException) {
            self::assertSame(1, $this->lostRuns->countOld());
        }

        $this->lostRuns->deliverAgain();
        self::assertSame([(string) $lost], $this->publisher->messagesFor(self::EXECUTE));
    }

    /**
     * An error would make Async Events deliver the event again, and then there are two runs
     */
    public function testAnEventWhileTheQueueIsDownStartsItsRunLater(): void
    {
        $dispatcher = $this->om()->create(Dispatcher::class, ['publisher' => new ThrowingPublisher()]);
        $run = $dispatcher->dispatch($this->workflowId, ['entity_id' => (int) $this->seededOrder()->getId()]);
        self::assertNotNull($run);
        $this->set((int) $run->getExecutionId(), ['queued_at' => $this->gmPast(900)]);

        $this->lostRuns->deliverAgain();

        self::assertSame([(string) $run->getExecutionId()], $this->publisher->messagesFor(self::EXECUTE));
    }

    public function testARunGoesOnWhereItWaited(): void
    {
        $id = $this->pendingSince(0);
        $this->om()->get(ExecuteConsumer::class)->process((string) $id);
        self::assertSame('waiting', $this->reloadExecution($id)->getStatus());
        // What ResumeSweeper does when the delay is over. Then the message gets lost.
        $this->set($id, ['status' => 'pending', 'queued_at' => $this->gmPast(900)]);

        $this->lostRuns->deliverAgain();

        self::assertSame([(string) $id], $this->publisher->messagesFor(self::RESUME));
        self::assertSame([], $this->publisher->messagesFor(self::EXECUTE));
    }

    /**
     * What is left when a consumer is killed: the queue doesn't deliver the message again
     */
    public function testARunThatStoppedBetweenTwoStepsGoesOn(): void
    {
        $id = $this->pendingSince(0);
        $this->om()->get(ExecuteConsumer::class)->process((string) $id);
        $steps = $this->table('mageos_workflow_execution_step');
        $this->db()->update($steps, ['status' => 'complete', 'resume_at' => null], ['execution_id = ?' => $id]);
        $this->set($id, ['status' => 'running', 'current_step' => 's2', 'queued_at' => $this->gmPast(900)]);

        $isD1 = ['execution_id = ?' => $id, 'step_key = ?' => 'd1'];
        $this->db()->update($steps, ['status' => 'running', 'claimed_at' => $this->gmPast(900)], $isD1);
        $this->lostRuns->deliverAgain();
        self::assertSame(0, $this->publisher->count(), 'A step is running, so ResumeSweeper takes care');

        $this->db()->update($steps, ['status' => 'complete'], ['execution_id = ?' => $id]);
        $this->lostRuns->deliverAgain();
        $this->lostRuns->deliverAgain();
        self::assertSame([(string) $id], $this->publisher->messagesFor(self::EXECUTE));

        $this->om()->get(ExecuteConsumer::class)->process((string) $id);
        self::assertSame(['s1', 'd1', 's2', 'd2'], $this->stepKeys($id));

        $this->set($id, ['status' => 'running', 'queued_at' => $this->gmPast(90000)]);
        $this->db()->update($steps, ['status' => 'running', 'claimed_at' => $this->gmPast(89000)], $isD1);
        self::assertSame(1, $this->lostRuns->countOld(), 'At a step, but for too long to go on by itself');
        self::assertTrue($this->lostRuns->start($id));
    }

    public function testCopiesOfMessagesChangeNothing(): void
    {
        $id = $this->pendingSince(0);
        $execute = $this->om()->get(ExecuteConsumer::class);
        $resume = $this->om()->get(ResumeConsumer::class);

        $execute->process((string) $id);
        $execute->process((string) $id);
        $resume->process((string) $id);
        self::assertSame(['s1', 'd1'], $this->stepKeys($id), 'Still in the first delay');

        $this->set($id, ['status' => 'pending']);
        // A late copy of the first message must not start the run from the beginning
        $execute->process((string) $id);
        self::assertSame('pending', $this->reloadExecution($id)->getStatus());

        $resume->process((string) $id);
        $resume->process((string) $id);
        self::assertSame(['s1', 'd1', 's2', 'd2'], $this->stepKeys($id));
        self::assertSame('waiting', $this->reloadExecution($id)->getStatus(), 'In the second delay, once');

        // After the last delay there is no next step, and still nothing starts over
        $this->set($id, ['status' => 'pending']);
        $execute->process((string) $id);
        self::assertSame('pending', $this->reloadExecution($id)->getStatus());
        $resume->process((string) $id);
        self::assertSame('complete', $this->reloadExecution($id)->getStatus());
    }

    private function pendingSince(int $secondsAgo): int
    {
        $id = (int) $this->seedExecution(
            $this->workflowId,
            $this->definition,
            (int) $this->seededOrder()->getId(),
            1
        )->getExecutionId();
        $this->set($id, ['queued_at' => $this->gmPast($secondsAgo)]);
        self::assertSame(WorkflowExecutionInterface::STATUS_PENDING, $this->reloadExecution($id)->getStatus());

        return $id;
    }

    /**
     * @param array<string, ?string> $data
     */
    private function set(int $executionId, array $data): void
    {
        if (isset($data['queued_at'])) {
            $data += ['triggered_at' => $data['queued_at']]; // never later than that
        }
        $this->db()->update($this->table('mageos_workflow_execution'), $data, ['execution_id = ?' => $executionId]);
    }
}
