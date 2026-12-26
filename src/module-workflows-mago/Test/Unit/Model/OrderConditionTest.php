<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsMago\Test\Unit\Model;

use MageOS\WorkflowsMago\Model\OrderCondition;
use PHPUnit\Framework\TestCase;

class OrderConditionTest extends TestCase
{
    public function testTheComparisonAndBaseCurrencyStayExact(): void
    {
        $this->assertSame('If the order total is over 0', $this->describe(['value' => '0']));
        $this->assertSame('If the order total is at least 500.75', $this->describe(['operator' => '>=']));
        $this->assertSame('If the subtotal in base currency is under 500.75', $this->describe([
            'attribute' => 'base_subtotal',
            'operator' => '<',
        ]));
    }

    public function testAmbiguousAndPrivateDetailsAreOmitted(): void
    {
        foreach ([
            ['value' => '500 or 750'],
            ['value' => 'customer@example.com'],
            ['value' => '{{order.customer_id}}'],
            ['value' => ['a']],
            ['conditions' => []],
            ['type' => 'SomethingElse'],
            ['attribute' => 'customer_id'],
            ['operator' => '()'],
        ] as $test) {
            $this->assertNull($this->describe($test));
        }
        foreach ([['value' => 0], ['type' => 'Other'], ['conditions' => [[], []]]] as $group) {
            $this->assertNull($this->describe([], $group));
        }
        $this->assertNull(OrderCondition::describe('not json'));
    }

    /**
     * @param array<string, mixed> $leaf
     * @param array<string, mixed> $group
     */
    private function describe(array $leaf, array $group = []): ?string
    {
        $prefix = 'MageOS\\WorkflowsSales\\Model\\Rule\\Condition\\Order\\';
        return OrderCondition::describe(json_encode($group + [
            'type' => $prefix . 'Combine',
            'value' => '1',
            'aggregator' => 'all',
            'conditions' => [$leaf + [
                'type' => $prefix . 'Attribute',
                'attribute' => 'grand_total',
                'operator' => '>',
                'value' => '500.75',
            ]],
        ], JSON_THROW_ON_ERROR));
    }
}
