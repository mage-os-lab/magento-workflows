<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Engine\CircuitBreaker;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Observer\TellAboutProblem;
use MageOS\Workflows\Test\Unit\Stub\InMemoryWorkflows;
use MageOS\Workflows\Test\Unit\Stub\RecordingNotifier;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class TellAboutProblemTest extends TestCase
{
    private RecordingNotifier $notifier;

    private RecordingResourceConnection $resource;

    public function setUp(): void
    {
        $this->notifier = new RecordingNotifier();
        $this->resource = new RecordingResourceConnection();
    }

    public function testTheFirstProblemPutsAMessageIntoTheInbox(): void
    {
        $this->reportFailure();

        $this->assertCount(1, $this->notifier->messages);
        $message = $this->notifier->messages[0];
        $this->assertSame('The workflow "Big orders" has a problem', $message['title']);
        $this->assertStringContainsString('filters', $message['url']);
        // Everybody in the admin can read it
        $this->assertStringNotContainsString('jane@example.com', implode(' ', $message));
    }

    public function testKeepsQuietUntilItIsClaimedAgain(): void
    {
        $this->resource->affected = [0];
        $this->reportFailure();

        $this->assertSame([], $this->notifier->messages);
        $where = array_keys($this->resource->updates[0][2]);
        $this->assertSame(['workflow_id = ?', 'error_told_at IS NULL OR error_told_at <= ?'], $where);
    }

    public function testAPausedWorkflowHasItsOwnMessage(): void
    {
        $this->reportFailure(WorkflowExecutionInterface::MODE_LIVE, CircuitBreaker::EVENT_SUSPENDED);

        $this->assertSame([], $this->notifier->messages);
        $this->assertCount(1, $this->resource->updates, 'the error behind it needs none either');
    }

    public function testAStepThatIsTriedAgainIsToldBeforeTheRunFails(): void
    {
        $this->reportFailure(WorkflowExecutionInterface::MODE_LIVE, RetryLater::EVENT_FIRST);

        $this->assertStringContainsString('is being tried again since', $this->notifier->messages[0]['description']);
        $this->assertSame([], $this->resource->updates, 'The failure of the run is still news');
    }

    public function testTestsAreNoProblem(): void
    {
        $this->reportFailure(WorkflowExecutionInterface::MODE_DRY_RUN);

        $this->assertSame([], $this->notifier->messages);
        $this->assertSame([], $this->resource->updates);
    }

    public function testABrokenInboxDoesNotStopTheRun(): void
    {
        $this->notifier->isBroken = true;
        $this->reportFailure();

        $this->assertSame([], $this->notifier->messages);
    }

    private function reportFailure(
        string $mode = WorkflowExecutionInterface::MODE_LIVE,
        string $event = 'workflow_execution_failed'
    ): void {
        $workflows = new InMemoryWorkflows();
        $workflows->rows[3] = ['workflow_id' => 3, 'name' => 'Big orders'];
        $execution = new WorkflowExecutionStub('uuid', 9, 1);
        $execution->setExecutionId(50)->setWorkflowId(3)->setMode($mode);

        (new TellAboutProblem(
            $this->resource,
            $workflows->repository(),
            $this->notifier,
            new StubBackendUrl(),
            new NullLogger(),
            new StubTimezone()
        ))->execute(new Observer(['event' => new Event([
            'name' => $event,
            'execution' => $execution,
            'error' => 'jane@example.com was refused',
            'step_key' => 's1',
        ])]));
    }
}
