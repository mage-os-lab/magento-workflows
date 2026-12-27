<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Validation\Check\CompletenessCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use PHPUnit\Framework\TestCase;

class CompletenessCheckTest extends TestCase
{
    /**
     * @param array<string, mixed> $definition
     * @return string[] "step key: message"
     */
    private function check(array $definition, bool $enabled = true, ?StubAction $action = null): array
    {
        $action ??= new class ('shop.act', 'Send Email') extends StubAction {
            public function getConfigForm(): array
            {
                return [
                    ['name' => 'to', 'label' => 'Recipient', 'type' => 'text', 'required' => true],
                    ['name' => 'mode', 'label' => 'Mode', 'type' => 'select'],
                    ['name' => 'body', 'label' => 'Body', 'type' => 'textarea', 'required' => true,
                        'depends' => ['mode' => ['own']]],
                ];
            }
        };
        $messages = (new CompletenessCheck(new ActionPool([$action->getCode() => $action])))->check(
            new ValidationSubject((string) json_encode($definition), null, 'event', 'x', 'sales_order', null, $enabled),
            new ValidationContext()
        );
        return array_map(static fn ($m): string => $m->getStepKey() . ': ' . $m->getMessage(), $messages);
    }

    public function testNamesEveryMissingPieceOfAnUnfinishedDefinition(): void
    {
        $steps = [
            'a' => ['type' => 'action'],
            'b' => ['type' => 'action', 'action' => 'shop.act', 'config' => ['to' => ' ', 'mode' => 'own']],
            'c' => ['type' => 'wait', 'config' => ['event' => 'x']],
            'd' => ['type' => 'switch'],
            'e' => ['type' => 'branch', 'conditions_serialized' => '{"conditions":[]}'],
            'f' => ['type' => 'action', 'action' => ['shop.act']],
        ];
        $this->assertSame([
            ': Connect the start to the first step.',
            'a: Choose what this step does.',
            'b: "Recipient" is missing.',
            'b: "Body" is missing.',
            'c: Choose how long to wait at most.',
            'd: Add at least one path.',
            'e: This check has no condition, so it always goes on with "Yes".',
            'f: Choose what this step does.',
        ], $this->check(['schema' => 4, 'steps' => $steps]));
    }

    public function testAWorkflowNeedsARecordTypeHoweverItStarts(): void
    {
        $definition = '{"schema":5,"entry":"a","steps":{"a":{"type":"stop"}}}';
        $check = new CompletenessCheck(new ActionPool([]));
        foreach (['event' => 'x', 'schedule' => '0 9 * * *', 'manual' => ''] as $type => $ref) {
            foreach (['' => 1, 'none' => 0] as $entityType => $errors) {
                $subject = new ValidationSubject($definition, null, $type, $ref, $entityType, null, true);
                $this->assertCount($errors, $check->check($subject, new ValidationContext()), $type . $entityType);
            }
        }
    }

    public function testOneConditionNeedsNoGroup(): void
    {
        $condition = '{"type":"CompareValue","attribute":"steps.a.answer","operator":"==","value":"yes"}';
        $steps = ['a' => ['type' => 'branch', 'conditions_serialized' => $condition]];
        $this->assertSame([], $this->check(['schema' => 5, 'steps' => $steps, 'entry' => 'a']));
    }

    public function testAFieldThatDoesntApplyIsNotMissing(): void
    {
        $steps = ['a' => ['type' => 'action', 'action' => 'shop.act', 'config' => ['to' => 'x', 'mode' => 'template']]];

        $this->assertSame([], $this->check(['schema' => 4, 'entry' => 'a', 'steps' => $steps]));
    }

    /**
     * The editor doesn't store a default nobody touched. A required switch is a
     * confirmation, such as "Yes, delete the customer for good".
     */
    public function testDefaultsCountAndConfirmationsMustBeOn(): void
    {
        $action = new class ('shop.delete', 'Delete') extends StubAction {
            public function getConfigForm(): array
            {
                return [
                    ['name' => 'mode', 'label' => 'Mode', 'type' => 'select', 'required' => true, 'default' => 'own'],
                    ['name' => 'body', 'label' => 'Body', 'type' => 'textarea', 'required' => true,
                        'depends' => ['mode' => ['own']]],
                    ['name' => 'confirm', 'label' => 'Yes, delete it', 'type' => 'boolean', 'required' => true],
                ];
            }
        };
        $cases = [
            [[], ['a: "Body" is missing.', 'a: "Yes, delete it" is missing.']],
            [['body' => 'x', 'confirm' => false], ['a: "Yes, delete it" is missing.']],
            [['body' => 'x', 'confirm' => '1'], []],
            [['mode' => 'template', 'confirm' => true], []],
        ];
        foreach ($cases as [$config, $expected]) {
            $steps = ['a' => ['type' => 'action', 'action' => 'shop.delete', 'config' => $config]];
            $this->assertSame($expected, $this->check(['schema' => 4, 'entry' => 'a', 'steps' => $steps], true, $action));
        }
    }

    public function testAWorkflowWithoutStepsIsIncompleteOnlyWhenItShallRun(): void
    {
        $this->assertCount(1, $this->check(['schema' => 4, 'steps' => []]));
        $this->assertSame([], $this->check(['schema' => 4, 'steps' => []], false));
    }
}
