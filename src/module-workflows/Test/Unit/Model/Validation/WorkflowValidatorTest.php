<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Rule\AttributeClassifier;
use MageOS\Workflows\Model\Trigger\SnapshotShapeProvider;
use MageOS\Workflows\Model\Validation\Check\ActionAuthorizationCheck;
use MageOS\Workflows\Model\Validation\Check\ActionCodesCheck;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\Check\ConditionsShapeCheck;
use MageOS\Workflows\Model\Validation\Check\GraphCheck;
use MageOS\Workflows\Model\Validation\Check\ProfileCheck;
use MageOS\Workflows\Model\Validation\Check\StructuralCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class WorkflowValidatorTest extends TestCase
{
    private function validator(
        bool $authorized = true,
        array $profiles = [],
        array $publishChecks = []
    ): WorkflowValidator {
        $pool = new ActionPool([
            'order.add_comment' => new StubAction('order.add_comment', 'Add Order Comment'),
            'notify.webhook' => new StubAction(
                'notify.webhook',
                'Call a Webhook',
                'MageOS_Workflows::action_notify'
            ),
        ]);
        $authorization = new class ($authorized) implements AuthorizationInterface {
            public function __construct(private readonly bool $allowed)
            {
            }

            public function isAllowed($resource, $privilege = null)
            {
                return $this->allowed;
            }
        };

        return new WorkflowValidator(new StepNames($pool, new StubTriggerRegistry()), [
            'structural' => new StructuralCheck(),
            'graph' => new GraphCheck(),
            'profile' => new ProfileCheck($pool, new AttributeClassifier(), new SnapshotShapeProvider(), $profiles),
            'action_codes' => new ActionCodesCheck($pool),
            'action_authorization' => new ActionAuthorizationCheck($pool, $authorization),
            'conditions_shape' => new ConditionsShapeCheck(),
        ], $publishChecks);
    }

    public function testTrialsOnlyRunForAuthorizedValidPublications(): void
    {
        $trial = new class implements CheckInterface {
            public int $calls = 0;

            public function check(ValidationSubject $subject, ValidationContext $context): array
            {
                ++$this->calls;
                return [ValidationMessage::error('TRIAL_FAILED', 'Check the report.', 's1')];
            }
        };
        $publish = new ValidationContext(publishing: true);
        $subject = new ValidationSubject(json_encode($this->validDefinition(), JSON_THROW_ON_ERROR), enabled: true);
        $blocked = $this->validator(false, publishChecks: [$trial])->validate($subject, $publish);
        self::assertTrue($blocked->hasErrorWithCode(ActionAuthorizationCheck::CODE_ACTION_UNAUTHORIZED));
        $validator = $this->validator(publishChecks: [$trial]);
        $validator->validate($subject, new ValidationContext());
        $validator->validate($subject, new ValidationContext(dryRun: true, publishing: true));
        $validator->validate(new ValidationSubject('not a graph', enabled: true), $publish);
        $validator->validate($this->subject($this->validDefinition()), $publish);
        self::assertSame(0, $trial->calls);
        $result = $validator->validate($subject, $publish);
        self::assertSame(1, $trial->calls);
        self::assertTrue($result->hasErrorWithCode('TRIAL_FAILED'));
        self::assertSame('s1', $result->getErrors()[0]->getStepKey());
    }

    private function subject(array $definition, ?string $conditions = null): ValidationSubject
    {
        return new ValidationSubject((string) json_encode($definition), $conditions);
    }

    private function validDefinition(): array
    {
        return [
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'action', 'action' => 'order.add_comment', 'next' => 's2'],
                's2' => ['type' => 'stop'],
            ],
        ];
    }

    public function testValidWorkflowPasses(): void
    {
        $result = $this->validator()->validate(
            $this->subject($this->validDefinition(), '{"type":"combine","conditions":[]}'),
            new ValidationContext()
        );

        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getMessages());
    }

    public function testUnparseableDefinitionShortCircuitsToStructuralError(): void
    {
        $result = $this->validator()->validate(
            new ValidationSubject('{"schema": 99, "steps": {}, "entry": null}'),
            new ValidationContext()
        );

        $this->assertFalse($result->isValid());
        $this->assertCount(1, $result->getMessages());
        $this->assertSame(StructuralCheck::CODE_DEFINITION_INVALID, $result->getErrors()[0]->getCode());
        $this->assertStringContainsString('Unsupported definition schema', $result->getErrors()[0]->getMessage());
    }

    public function testUnknownActionCodeIsError(): void
    {
        $definition = $this->validDefinition();
        $definition['steps']['s1']['action'] = 'vendor.not_installed';

        $result = $this->validator()->validate($this->subject($definition), new ValidationContext());

        $this->assertTrue($result->hasErrorWithCode(ActionCodesCheck::CODE_ACTION_UNKNOWN));
        $this->assertSame('s1', $result->getErrors()[0]->getStepKey());
    }

    public function testUnauthorizedActionIsErrorInAdminContext(): void
    {
        $definition = $this->validDefinition();
        $definition['steps']['s1']['action'] = 'notify.webhook';

        $result = $this->validator(false)->validate($this->subject($definition), new ValidationContext());

        $this->assertTrue($result->hasErrorWithCode(ActionAuthorizationCheck::CODE_ACTION_UNAUTHORIZED));
    }

    public function testAuthorizationSkippedInSystemMode(): void
    {
        $definition = $this->validDefinition();
        $definition['steps']['s1']['action'] = 'notify.webhook';

        $result = $this->validator(false)->validate(
            $this->subject($definition),
            new ValidationContext(ValidationContext::MODE_SYSTEM)
        );

        $this->assertTrue($result->isValid());
    }

    public function testAuthorizationSkippedOnDryRun(): void
    {
        $definition = $this->validDefinition();
        $definition['steps']['s1']['action'] = 'notify.webhook';

        $result = $this->validator(false)->validate(
            $this->subject($definition),
            new ValidationContext(ValidationContext::MODE_ADMIN_CONTEXT, ValidationContext::KIND_STANDARD, true)
        );

        $this->assertTrue($result->isValid());
    }

    public function testMalformedRootConditionsIsError(): void
    {
        $result = $this->validator()->validate(
            $this->subject($this->validDefinition(), '{oops'),
            new ValidationContext()
        );

        $this->assertTrue($result->hasErrorWithCode(ConditionsShapeCheck::CODE_CONDITIONS_INVALID));
    }

    public function testMalformedBranchConditionsIsErrorWithStepTarget(): void
    {
        $definition = $this->validDefinition();
        $definition['steps']['s1'] = [
            'type' => 'branch',
            'conditions_serialized' => 'not-json',
            'on_true' => 's2',
            'on_false' => null,
        ];

        $result = $this->validator()->validate($this->subject($definition), new ValidationContext());

        $this->assertTrue($result->hasErrorWithCode(ConditionsShapeCheck::CODE_CONDITIONS_INVALID));
        $this->assertSame('s1', $result->getErrors()[0]->getStepKey());
    }

    public function testWarningsDoNotInvalidate(): void
    {
        $definition = $this->validDefinition();
        $definition['steps']['orphan'] = ['type' => 'stop'];

        $result = $this->validator()->validate($this->subject($definition), new ValidationContext());

        $this->assertTrue($result->isValid());
        $this->assertCount(1, $result->getWarnings());
        $this->assertSame(GraphCheck::CODE_UNREACHABLE_STEP, $result->getWarnings()[0]->getCode());
    }

    public function testProfileCheckInertWithoutProfileForKind(): void
    {
        $result = $this->validator(true, ['aggregated' => ['step_types' => ['action', 'stop']]])
            ->validate($this->subject($this->validDefinition()), new ValidationContext());

        $this->assertTrue($result->isValid());
    }

    public function testProfileCheckEnforcesStepTypeAllowlist(): void
    {
        $definition = $this->validDefinition();
        $definition['steps']['d1'] = ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => null];
        $definition['steps']['s2']['type'] = 'stop';

        $result = $this->validator(true, ['aggregated' => ['step_types' => ['action', 'stop']]])
            ->validate(
                $this->subject($definition),
                new ValidationContext(ValidationContext::MODE_ADMIN_CONTEXT, 'aggregated')
            );

        $this->assertTrue($result->hasErrorWithCode(ProfileCheck::CODE_STEP_TYPE_FORBIDDEN));
    }

    public function testSwitchCaseConditionsShapeChecked(): void
    {
        $definition = [
            'schema' => 3,
            'entry' => 'sw',
            'steps' => [
                'sw' => [
                    'type' => 'switch',
                    'cases' => [
                        ['key' => 'bad', 'conditions_serialized' => '{broken', 'next' => null],
                    ],
                    'default' => null,
                ],
            ],
        ];

        $result = $this->validator()->validate($this->subject($definition), new ValidationContext());

        $this->assertTrue($result->hasErrorWithCode(ConditionsShapeCheck::CODE_CONDITIONS_INVALID));
        $errors = $result->getErrors();
        $this->assertSame('sw', $errors[0]->getStepKey());
        $this->assertSame('case:bad', $errors[0]->getEdge());
    }

    public function testNamesTheStepWhereTheMessageStandsAlone(): void
    {
        $definition = [
            'schema' => 4,
            'entry' => 'c',
            'steps' => ['c' => ['type' => 'branch', 'conditions_serialized' => '{broken', 'on_true' => null]],
        ];
        $text = fn (array $definition): string => ValidationMessage::toText(
            $this->validator()->validate($this->subject($definition), new ValidationContext())->getErrors()[0]
        );

        $this->assertSame(0, strpos($text($definition), 'Step "Check a condition": '));
        $definition['ui'] = ['nodes' => ['c' => ['title' => 'Is it a big order?']]];
        $this->assertSame(0, strpos($text($definition), 'Step "Is it a big order?": '));
    }
}
