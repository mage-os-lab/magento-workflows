<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Rule;

use Magento\Rule\Model\Condition\Combine;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use PHPUnit\Framework\TestCase;

class ConditionTypeResolverTest extends TestCase
{
    private ConditionTypeResolver $resolver;

    public function setUp(): void
    {
        $this->resolver = new ConditionTypeResolver(['Old\Combine' => Combine::class]);
    }

    public function testRenamesNestedConditions(): void
    {
        $tree = ['type' => '\Old\Combine', 'conditions' => [['type' => 'Old\Combine'], ['type' => 'Other']]];

        $this->assertSame(
            ['type' => Combine::class, 'conditions' => [['type' => Combine::class], ['type' => 'Other']]],
            $this->resolver->normalizeTree($tree)
        );
    }

    public function testLeavesUntouchedDocumentsByteIdentical(): void
    {
        foreach ([null, '', 'not json', '{ "type" : "Other" }'] as $serialized) {
            $this->assertSame($serialized, $this->resolver->normalizeSerialized($serialized));
        }
        $definition = '{ "schema": 1, "entry": "a", "steps": {"a": {"type": "stop"}} }';
        $this->assertSame($definition, $this->resolver->normalizeDefinition($definition));
        $this->assertSame('broken', $this->resolver->normalizeDefinition('broken'));
    }

    public function testRenamesBranchAndSwitchConditionsAndKeepsEmptyObjects(): void
    {
        $old = (string) json_encode(['type' => 'Old\Combine']);
        $new = (string) json_encode(['type' => Combine::class]);
        $definition = static fn (string $tree): string => (string) json_encode([
            'schema' => 4,
            'entry' => 'b',
            'steps' => [
                'b' => ['type' => 'branch', 'conditions_serialized' => $tree, 'on_true' => 's'],
                's' => ['type' => 'switch', 'cases' => [['key' => 'c', 'conditions_serialized' => $tree]]],
                'x' => ['type' => 'action', 'config' => new \stdClass()],
            ],
        ]);

        $this->assertSame($definition($new), $this->resolver->normalizeDefinition($definition($old)));
    }

    public function testFindsConditionsThatCannotBeLoaded(): void
    {
        $this->assertSame([], $this->resolver->findUnknownTypes([]));
        $this->assertSame([], $this->resolver->findUnknownTypes(['type' => Combine::class]));
        $this->assertSame(
            ['Gone\One', \stdClass::class, ''],
            $this->resolver->findUnknownTypes([
                'type' => Combine::class,
                'conditions' => [
                    ['type' => 'Gone\One'],
                    ['type' => Combine::class, 'conditions' => [['type' => \stdClass::class], ['type' => 'Gone\One']]],
                    ['attribute' => 'no type', 'conditions' => []],
                    'not a condition',
                ],
            ])
        );
    }
}
