<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Setup;

use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Setup\Patch\Data\NameEmptyConditions;
use PHPUnit\Framework\TestCase;

class NameEmptyConditionsTest extends TestCase
{
    private function rename(string $serialized): string
    {
        $patch = (new \ReflectionClass(NameEmptyConditions::class))->newInstanceWithoutConstructor();

        return (new \ReflectionMethod($patch, 'rename'))->invoke($patch, $serialized);
    }

    public function testComparingWithNothingMeantEmpty(): void
    {
        $tree = static fn (string $is, string $isNot): string => (string) json_encode(['type' => 'G', 'conditions' => [
            ['type' => 'A', 'attribute' => 'coupon_code', 'operator' => $is, 'value' => ''],
            ['type' => 'G', 'conditions' => [
                ['type' => 'A', 'attribute' => 'coupon_code', 'operator' => $isNot, 'value' => null],
                ['type' => 'A', 'attribute' => 'email', 'operator' => '{}', 'value' => ''],
                ['type' => 'A', 'attribute' => 'group', 'operator' => '==', 'value' => '0'],
            ]],
        ]]);

        $this->assertSame($tree('empty', '!empty'), $this->rename($tree('==', '!=')));
    }

    public function testEverythingElseStaysAsItIs(): void
    {
        foreach (['', 'broken', '{ "type": "G", "conditions": [] }'] as $serialized) {
            $this->assertSame($serialized, $this->rename($serialized));
        }
        $definition = '{"steps": {"b": {"type": "branch", "conditions_serialized": "{}", "config": {}}}}';
        $this->assertSame(
            $definition,
            (new ConditionTypeResolver())->mapDefinition($definition, fn (string $tree): string => $this->rename($tree))
        );
    }
}
