<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use Magento\Rule\Model\Condition\Combine;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Validation\Check\ConditionTypesCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use PHPUnit\Framework\TestCase;

class ConditionTypesCheckTest extends TestCase
{
    public function testReportsEveryPlaceWithAnUnknownCondition(): void
    {
        $messages = $this->check('Gone\Condition');

        $this->assertSame(
            [[null, null], ['b', null], ['s', 'case:vip']],
            array_map(static fn ($m): array => [$m->getStepKey(), $m->getEdge()], $messages)
        );
        foreach ($messages as $message) {
            $this->assertSame(ConditionTypesCheck::CODE_CONDITION_UNKNOWN, $message->getCode());
            $this->assertSame(ValidationMessage::SEVERITY_ERROR, $message->getSeverity());
            $this->assertTrue(str_contains($message->getMessage(), 'Gone\Condition'));
        }
    }

    public function testAcceptsKnownAndRenamedConditions(): void
    {
        $this->assertSame([], $this->check(Combine::class));
        $this->assertSame([], $this->check('Old\Combine'));
    }

    public function testLeavesEmptyAndMalformedTreesToTheShapeCheck(): void
    {
        $check = new ConditionTypesCheck(new ConditionTypeResolver());
        foreach ([null, '', '[]', '{}', 'broken'] as $conditions) {
            $this->assertSame([], $check->check(
                new ValidationSubject('{"schema":1,"entry":null,"steps":{}}', $conditions),
                new ValidationContext(ValidationContext::MODE_ADMIN_CONTEXT)
            ));
        }
    }

    private function check(string $type): array
    {
        $tree = (string) json_encode(['type' => Combine::class, 'conditions' => [['type' => $type]]]);
        $definition = (string) json_encode([
            'schema' => 3,
            'entry' => 'b',
            'steps' => [
                'b' => ['type' => 'branch', 'conditions_serialized' => $tree, 'on_true' => 's', 'on_false' => null],
                's' => [
                    'type' => 'switch',
                    'cases' => [['key' => 'vip', 'conditions_serialized' => $tree, 'next' => null], ['key' => 'any']],
                    'default' => null,
                ],
            ],
        ]);

        return (new ConditionTypesCheck(new ConditionTypeResolver(['Old\Combine' => Combine::class])))->check(
            new ValidationSubject($definition, $tree),
            new ValidationContext(ValidationContext::MODE_ADMIN_CONTEXT)
        );
    }
}
