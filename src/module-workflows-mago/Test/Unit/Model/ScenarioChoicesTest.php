<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Test\Unit\Model;

use MageOS\WorkflowsMago\Model\ScenarioChoices;
use PHPUnit\Framework\TestCase;

class ScenarioChoicesTest extends TestCase
{
    private const CATALOG = [
        'root' => 'Combine',
        'fields' => [
            'grand_total' => ['type' => 'Order', 'input' => 'numeric', 'label' => 'Order total'],
            'status' => [
                'type' => 'Order', 'input' => 'select', 'label' => 'Status',
                'options' => ['pending' => 'My status', 'processing' => 'Packing'],
            ],
            'store_id' => ['type' => 'Order', 'input' => 'numeric', 'label' => 'Website'],
        ],
    ];

    public function testTheAssistantOnlyReceivesPositionsInAnOrderedList(): void
    {
        $choices = ScenarioChoices::prepare($this->group([
            $this->field('grand_total', '>', '543.21'),
            $this->group([$this->field('status', '==', 'pending')]),
        ]), self::CATALOG);
        self::assertNotNull($choices);
        self::assertSame([
            'choices' => [3, 2],
            'rule' => ['all' => [
                [0, '>', 1],
                ['all' => [[1, '==', 0]], 'expected' => true],
            ], 'expected' => true],
        ], $choices->question());
        self::assertSame(['grand_total' => '543.22', 'status' => 'pending'], $choices->values([2, 0]));
        self::assertSame(['grand_total' => '543.21', 'status' => 'processing'], $choices->values([1, 1]));
        self::assertSame(['grand_total' => 'Order total', 'status' => 'Status'], $choices->labels());
    }

    public function testBoundariesOnTheSameFieldShareOneSetOfChoices(): void
    {
        $choices = ScenarioChoices::prepare($this->group([
            $this->field('grand_total', '>=', '200'),
            $this->field('grand_total', '<', '500.00'),
        ]), self::CATALOG);
        self::assertNotNull($choices);
        self::assertSame([6], $choices->question()['choices']);
        self::assertSame(['grand_total' => '499.99'], $choices->values([3]));
        self::assertSame(['grand_total' => '500'], $choices->values([4]));
        foreach ([[], [true], ['2'], [-1], [6], [0, 0], ['grand_total' => 1], [[]]] as $bad) {
            self::assertNull($choices->values($bad));
        }
    }

    public function testNoNegativeOrderTotalsOrInventedChoicesForAnInvertedGroup(): void
    {
        $choices = ScenarioChoices::prepare(['aggregator' => 'any', 'value' => '0'] + $this->group([
            $this->field('grand_total', '>', '0.00'),
        ]), self::CATALOG);
        self::assertNotNull($choices);
        self::assertSame(['any' => [[0, '>', 0]], 'expected' => false], $choices->question()['rule']);
        self::assertSame(['grand_total' => '0'], $choices->values([0]));
        self::assertSame(['grand_total' => '0.01'], $choices->values([1]));
        self::assertNull($choices->values([2]));
    }

    public function testRejectsTheEntireRuleWhenPartOfItCannotBeModelled(): void
    {
        $valid = $this->field('grand_total', '>', '100');
        foreach ([
            $this->field('grand_total', '>', '{{secrets.key}}'),
            $this->field('grand_total', '>', '1e500'),
            $this->field('grand_total', 'arbitrary text', '123'),
            $this->field('status', '==', 'other'),
            $this->field('store_id', '==', '83'),
            $this->field('customer_email', '==', 'test@example.com'),
            ['type' => 'Unknown'] + $valid,
            $this->group([]),
            ['attribute' => []] + $valid,
        ] as $invalid) {
            self::assertNull(ScenarioChoices::prepare($this->group([$valid, $invalid]), self::CATALOG));
        }
        self::assertNull(ScenarioChoices::prepare($this->group(array_fill(0, 50, $valid)), self::CATALOG));
    }

    private function field(string $attribute, string $operator, string $value): array
    {
        return ['type' => 'Order', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value];
    }

    private function group(array $conditions): array
    {
        return ['type' => 'Combine', 'aggregator' => 'all', 'value' => '1', 'conditions' => $conditions];
    }
}
