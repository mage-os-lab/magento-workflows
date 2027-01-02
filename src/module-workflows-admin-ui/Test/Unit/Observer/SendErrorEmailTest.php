<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Framework\Mail\Template\TransportBuilder;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Engine\CircuitBreaker;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Model\Webapi\StepDetailRedactor;
use MageOS\Workflows\Test\Unit\Stub\InMemoryWorkflows;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\SecretsProviderStub;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use MageOS\WorkflowsAdminUi\Model\Execution\StepDescriber;
use MageOS\WorkflowsAdminUi\Observer\SendErrorEmail;
use MageOS\WorkflowsAdminUi\Test\Unit\Stub\ValueFormatterStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class SendErrorEmailTest extends TestCase
{
    private RecordingResourceConnection $resource;

    /** @var object{sent: array<int, array{template: string, to: string[], vars: array<string, string>}>, broken: bool} */
    private object $mail;

    private WorkflowExecutionStub $execution;

    public function setUp(): void
    {
        $this->resource = new RecordingResourceConnection();
        $this->execution = new WorkflowExecutionStub('uuid', 9, 1);
        $this->execution->setExecutionId(50)->setWorkflowId(3)
            ->setMode(WorkflowExecutionInterface::MODE_LIVE)
            ->setContext((string) json_encode(['workflow' => ['entity_type' => 'sales_order']]))
            ->setDefinitionSnapshot((string) json_encode(['steps' => ['ask' => ['type' => 'approval']]]));
        $this->mail = new class () extends TransportBuilder {
            public array $sent = [];

            public bool $broken = false;

            private array $next = [];

            public function __construct()
            {
            }

            public function setTemplateIdentifier($id): self
            {
                $this->next = ['template' => $id];
                return $this;
            }

            public function setTemplateOptions($options): self
            {
                return $this;
            }

            public function setTemplateVars($vars): self
            {
                $this->next['vars'] = $vars;
                return $this;
            }

            public function setFromByScope($scope, $storeId = null): self
            {
                return $this;
            }

            public function addTo($email, $name = ''): self
            {
                $this->next['to'] = $email;
                return $this;
            }

            public function getTransport()
            {
                return $this;
            }

            public function sendMessage(): void
            {
                if ($this->broken) {
                    throw new \RuntimeException('no connection');
                }
                $this->sent[] = $this->next;
            }
        };
    }

    public function testTellsWhatFailedAndWhere(): void
    {
        $this->reportFailure('a@example.com, broken, b@example.com', 'token s3cr3t refused');

        self::assertSame([[
            'template' => 'mageos_workflows_error_email',
            'vars' => [
                'workflow_name' => 'Big orders',
                'record' => 'sales_order 9',
                'step' => 'Ask for approval',
                'error' => 'token ***api*** refused',
                'run_url' => 'https://shop.test/admin/mageos_workflows/execution/view/execution_id/50',
            ],
            'to' => ['a@example.com', 'b@example.com'],
        ]], $this->mail->sent);
    }

    public function testTellsThatAWorkflowWasPausedNoMatterWhenTheLastEmailWent(): void
    {
        $this->resource->affected = [0];
        $this->reportFailure('a@example.com', 'It broke', [
            'name' => CircuitBreaker::EVENT_SUSPENDED,
            'failed_runs' => 10,
        ]);

        self::assertSame('mageos_workflows_paused_email', $this->mail->sent[0]['template']);
        self::assertSame('10', $this->mail->sent[0]['vars']['failed_runs']);
        // The error itself then needs no email of its own
        self::assertSame(['workflow_id = ?' => 3], $this->resource->updates[0][2]);
    }

    public function testTellsThatAStepIsTriedAgainAndStillThatTheRunFailed(): void
    {
        $this->reportFailure('a@example.com', 'no answer', ['name' => RetryLater::EVENT_FIRST]);

        self::assertSame(['no answer', '1'], [
            $this->mail->sent[0]['vars']['error'],
            $this->mail->sent[0]['vars']['is_tried_again'],
        ]);
        self::assertSame([], $this->resource->updates);
    }

    public function testKeepsQuietForAWeek(): void
    {
        $this->resource->affected = [0];
        $this->reportFailure('a@example.com');

        self::assertSame([], $this->mail->sent);
        [, , $where] = $this->resource->updates[0];
        $limit = $where['error_notified_at IS NULL OR error_notified_at <= ?'];
        self::assertTrue(abs(time() - 7 * 86400 - strtotime($limit . ' UTC')) < 5);
    }

    public function testDoesNothingWithoutAnAddress(): void
    {
        $this->reportFailure('');
        $this->reportFailure('not an address');

        self::assertSame([], $this->mail->sent);
        self::assertSame([], $this->resource->updates);
    }

    public function testIgnoresTests(): void
    {
        $this->execution->setMode(WorkflowExecutionInterface::MODE_DRY_RUN);
        $this->reportFailure('a@example.com');

        self::assertSame([], $this->mail->sent);
        self::assertSame([], $this->resource->updates);
    }

    public function testTriesAgainAfterAnHourIfTheEmailCanNotBeSent(): void
    {
        $this->mail->broken = true;
        $this->reportFailure('a@example.com');

        [, $data] = $this->resource->updates[1];
        $nextTry = strtotime($data['error_notified_at'] . ' UTC') + 7 * 86400;
        self::assertTrue(abs(time() + 3600 - $nextTry) < 5);
    }

    private function reportFailure(string $recipients, string $error = 'It broke', array $event = []): void
    {
        $workflows = new InMemoryWorkflows();
        $workflows->rows[3] = ['workflow_id' => 3, 'name' => 'Big orders'];
        $recordLinks = new class () extends RecordLinks {
            public function __construct()
            {
            }

            public function get(array $runs): array
            {
                return [$runs[0]['execution_id'] => [
                    'label' => $runs[0]['entity_type'] . ' ' . $runs[0]['entity_id'],
                    'url' => '',
                ]];
            }
        };
        $observer = new SendErrorEmail(
            new StubScopeConfig(['mageos_workflows/notifications/error_email' => $recipients]),
            $this->resource,
            $workflows->repository(),
            $recordLinks,
            new StepDescriber(
                new ActionPool(),
                new StepDetailRedactor(),
                new SecretsProviderStub(['api' => 's3cr3t']),
                new ValueFormatterStub(),
                $names = new StepNames(new ActionPool(), new StubTriggerRegistry())
            ),
            $names,
            new StubBackendUrl(),
            $this->mail,
            new NullLogger()
        );
        $observer->execute(new Observer(['event' => new Event([
            'execution' => $this->execution,
            'error' => $error,
            'step_key' => 'ask',
        ] + $event)]));
    }
}
