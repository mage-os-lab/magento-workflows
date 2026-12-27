<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model\Execution;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\DryRun\TraceStep;
use MageOS\Workflows\Model\DryRun\TraceStepStatus;
use MageOS\Workflows\Model\Webapi\StepDetailRedactor;
use MageOS\Workflows\Test\Unit\Stub\SecretsProviderStub;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\WorkflowsAdminUi\Model\Execution\StepDescriber;
use MageOS\WorkflowsAdminUi\Test\Unit\Stub\ValueFormatterStub;
use PHPUnit\Framework\TestCase;

class StepDescriberTest extends TestCase
{
    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function describe(array $step, array $row): array
    {
        return $this->describer()->describe($row + ['step_key' => 's1', 'status' => 'complete'], $step);
    }

    private function describer(): StepDescriber
    {
        $action = new class () implements
            ActionInterface,
            ActionMetadataInterface,
            ConfigFieldTypesInterface,
            DescribesOutputInterface {
            public function getConfigFieldTypes(): array
            {
                return ['question' => self::PROMPT, 'message' => self::MARKUP];
            }

            public function getCode(): string
            {
                return 'notify.mail';
            }

            public function getLabel(): string
            {
                return 'Send email';
            }

            public function getGroup(): string
            {
                return 'Notify';
            }

            public function getApplicableEntities(): array
            {
                return [];
            }

            public function getConfigForm(): array
            {
                return [
                    ['name' => 'to', 'label' => 'Recipient', 'type' => 'text', 'step_title' => 'Send email to %1'],
                    ['name' => 'content', 'label' => 'Content', 'type' => 'select', 'default' => 'text', 'options' => [
                        ['value' => 'text', 'label' => 'Text'],
                        ['value' => 'template', 'label' => 'Email template'],
                    ]],
                ];
            }

            public function getAclResource(): ?string
            {
                return null;
            }

            public function getOutputFields(): array
            {
                return ['message_id' => 'Message', 'status' => 'Status code. 200 is fine', 'fee' => 'Fee', 'sent' => 'Emails',
                    'content' => 'New content'];
            }

            public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return ActionResult::success();
            }
        };
        $actions = new ActionPool(['notify.mail' => $action]);

        return new StepDescriber(
            $actions,
            new StepDetailRedactor(),
            new SecretsProviderStub(['shop' => 'geheim-1234']),
            new ValueFormatterStub(),
            new StepNames($actions, new StubTriggerRegistry())
        );
    }

    public function testTheWaitShowsWhichPublishedVersionItPickedUp(): void
    {
        $described = $this->describe(
            ['type' => 'delay', 'config' => ['duration' => 'PT1H', 'follow_changes' => true]],
            ['result' => '{"from_version":2,"to_version":5}']
        );
        self::assertSame('Continued with version 5 after waiting on version 2.', $described['note']);
    }

    public function testATestShowsOnlyWhatItKnows(): void
    {
        $step = ['type' => 'action', 'action' => 'notify.mail'];
        $describe = fn (string $type, TraceStepStatus $status, array $output): array => $this->describer()->describeTest(
            new TraceStep('s1', $type, $status, 'Send it', ['to' => 'a@example.com'], null, null, 'next', [], $output),
            ['type' => $type] + $step
        );

        $found = $describe('action', TraceStepStatus::WOULD_RUN, ['message_id' => 7, 'copy' => 'a@example.com']);
        $this->assertSame(['Recipient' => 'a@example.com'], $found['input']);
        $this->assertSame(['Message' => '7'], $found['output']);

        $this->assertSame([], $describe('action', TraceStepStatus::WOULD_RUN, ['message_id' => '[Message]'])['output']);
        $this->assertSame([], $describe('action', TraceStepStatus::SKIPPED, ['reason' => 'Sent already'])['output']);
        $this->assertSame(['input' => [], 'output' => []], $describe('delay', TraceStepStatus::WOULD_RUN, []));
    }

    public function testNamesWhatAnActionGotAndReturned(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], [
            'input' => '{"to":"a@example.com","cc":"","is_html":true}',
            'result' => '{"status":"success","output":{"message_id":7,"list":[1,2]}}',
        ]);

        $this->assertSame('Send email', $step['title']);
        $this->assertSame(['Recipient' => 'a@example.com', 'Is html' => 'Yes'], $step['input']);
        $this->assertSame('7', $step['output']['Message']);
        // A result the step doesn't explain
        $this->assertStringContainsString('1', $step['more']['List']);
        $this->assertSame('', $step['note']);
    }

    public function testResultsReadLikeInTexts(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], [
            'result' => '{"status":"success","output":{"status":200,"fee":"4.5000","sent":1}}',
        ]);

        $this->assertSame(['Status code' => '200', 'Fee' => '$4.50'], $step['output']);
        $this->assertSame(['Emails' => '1'], $step['more']);
    }

    public function testAResultIsCalledLikeTheChoiceInTheForm(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], [
            'input' => '{"content":"text"}',
            'result' => '{"status":"success","output":{"content":"template","previous_content":"text","fee":"text"}}',
        ]);

        $this->assertSame('Email template', $step['output']['New content']);
        $this->assertSame('Text', $step['more']['Previous content']);
        $this->assertSame('text', $step['output']['Fee']);
    }

    public function testShowsTextsForAnAiOrSlackTheWayPeopleWriteThem(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], [
            'input' => '{"question":"Angry? <data>So <b>bad</b></data>","message":"Tom &amp; Co &lt;3 &amp;lt;"}',
        ]);

        $this->assertSame(
            ['Question' => 'Angry? So <b>bad</b>', 'Message' => 'Tom & Co <3 &lt;'],
            $step['input']
        );
    }

    public function testAnEmailShowsItsDetailsOnce(): void
    {
        $row = [
            'input' => '{"to":"a@example.com","content":"text","subject":"Hello"}',
            'result' => '{"status":"success","output":{"message_id":7,"recipients":"a@example.com","title":"Hello"}}',
        ];
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], $row);

        $this->assertSame(['Recipient' => 'a@example.com', 'Subject' => 'Hello'], $step['input']);
        $this->assertSame(['Message' => '7'], $step['output']);
        $this->assertSame(['Content', 'Recipients', 'Title'], array_keys($step['more']));
    }

    public function testNeverShowsSecrets(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], [
            'input' => '{"to":"geheim-1234"}',
            'result' => '{"output":{"body":"token was geheim-1234"}}',
            'error' => 'Refused geheim-1234',
        ]);

        $this->assertStringNotContainsString('geheim', (string) json_encode($step));
    }

    public function testATrialRunSaysSo(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], [
            'result' => '{"status":"success","output":{"simulated":true,"note":"would run notify.mail"}}',
        ]);

        $this->assertStringContainsString('Trial run', $step['note']);
        $this->assertSame([], $step['output']);
    }

    public function testSaysWhyThereWasNothingToDo(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'notify.mail'], [
            'result' => '{"status":"skipped","output":{"reason":"This email was already sent."}}',
        ]);

        $this->assertTrue($step['nothing_to_do']);
        $this->assertSame('This email was already sent.', $step['note']);
        $this->assertSame([], $step['output']);
    }

    public function testExplainsDecisions(): void
    {
        $check = ['label' => 'Total', 'actual' => '12', 'matched' => false];
        $branch = $this->describe(['type' => 'branch'], [
            'result' => (string) json_encode(['result' => false, 'checks' => [$check]]),
        ]);
        $this->assertSame('The conditions are not met.', $branch['note']);
        $this->assertSame([['title' => '', 'checks' => [$check]]], $branch['checks']);

        $switch = $this->describe(
            ['type' => 'switch', 'cases' => [['key' => 'a', 'label' => 'Germany'], ['key' => '5_stars']]],
            ['result' => (string) json_encode(['matched' => '5_stars', 'checks' => ['a' => [$check]]])]
        );
        $this->assertSame('Took the path "5 stars".', $switch['note']);
        $this->assertSame('Germany', $switch['checks'][0]['title']);

        $wait = $this->describe(['type' => 'wait'], ['result' => '{"resolution":"timeout"}']);
        $this->assertStringContainsString('in time', $wait['note']);

        $decided = fn (string $result): string => $this->describe(['type' => 'approval'], ['result' => $result])['note'];
        $this->assertSame(
            'Approved by Dora Test: "Called the customer"',
            $decided('{"resolution":"approved","decided_by":"Dora Test","note":"Called the customer"}')
        );
        $this->assertSame('Rejected by Dora Test.', $decided('{"resolution":"rejected","decided_by":"Dora Test"}'));
    }

    public function testCountsTheItemsOfALoop(): void
    {
        $note = fn (array $output): string => $this->describe(
            ['type' => 'foreach'],
            ['result' => (string) json_encode(['status' => 'success', 'output' => $output])]
        )['note'];

        $this->assertSame('3 items, no errors.', $note(['count' => 3, 'failed' => 0]));
        $this->assertSame('1 of 3 items failed.', $note(['count' => 3, 'failed' => 1]));
        $this->assertSame('2 items, all failed.', $note(['count' => 2, 'failed' => 2]));
        $this->assertSame('The list was empty.', $note(['count' => 0, 'message' => 'The list was empty.']));
    }

    public function testAnUninstalledActionKeepsItsCode(): void
    {
        $step = $this->describe(['type' => 'action', 'action' => 'gone.action'], ['input' => 'broken json']);

        $this->assertSame('gone.action', $step['title']);
        $this->assertSame([], $step['input']);
    }
}
