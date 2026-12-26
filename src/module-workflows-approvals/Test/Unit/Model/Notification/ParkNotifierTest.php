<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Model\Notification;

use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsApprovals\Model\Notification\ParkNotifier;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What the messages say is in Test/Integration/Model/ApprovalMessagesTest
 */
class ParkNotifierTest extends TestCase
{
    public function testAMessageThatCannotBeSentDoesNotStopTheWorkflow(): void
    {
        // Without its services, every message fails
        $notifier = (new \ReflectionClass(ParkNotifier::class))->newInstanceWithoutConstructor();
        $logger = new class extends NullLogger {
            public string $error = '';

            public function error($message, array $context = []): void
            {
                $this->error = (string) $message;
            }
        };
        (new \ReflectionProperty(ParkNotifier::class, 'logger'))->setValue($notifier, $logger);

        $notifier->notify(new WorkflowExecutionStub(), 'ask', 'some-uuid', 'Cancel the order?', '', '2026-12-31 10:00:00');

        $this->assertStringContainsString('some-uuid', $logger->error);
    }
}
