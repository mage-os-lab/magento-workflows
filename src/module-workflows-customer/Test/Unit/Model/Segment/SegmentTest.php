<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Test\Unit\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use MageOS\WorkflowsCustomer\Model\Segment\Segment;
use PHPUnit\Framework\TestCase;

class SegmentTest extends TestCase
{
    public function testKeepsDecimalAmountsAsTextAndNormalizesIntegers(): void
    {
        $segment = new Segment('test', 'Returning', 1, 'USD', 'all', [
            ['field' => 'orders', 'operator' => 'gte', 'value' => 3],
            ['field' => 'spent', 'operator' => 'gte', 'value' => ' 100.0025 '],
            ['field' => 'birthday', 'operator' => 'today'],
        ]);
        self::assertSame(['3', '100.0025', ''], array_column($segment->rules, 'value'));
        self::assertTrue($segment->uses('registered', 'orders'));
        self::assertFalse($segment->uses('country', 'last_order'));
    }

    public function testRejectsInvalidRules(): void
    {
        foreach (self::invalid() as $name => [$match, $rules]) {
            try {
                new Segment('test', 'Test', 1, 'EUR', $match, $rules);
                $this->fail($name);
            } catch (LocalizedException $error) {
                $this->assertTrue($error->getMessage() !== '', $name);
            }
        }
    }

    /** @return array<string,array{string,array<mixed>}> */
    private static function invalid(): array
    {
        $valid = ['field' => 'orders', 'operator' => 'eq', 'value' => '0'];
        return [
            'empty' => ['all', []],
            'too many' => ['any', array_fill(0, Segment::MAX_RULES + 1, $valid)],
            'not a list' => ['all', ['a' => $valid]],
            'not a rule' => ['all', [true]],
            'not an amount' => ['all', [['field' => 'spent', 'value' => '1e10'] + $valid]],
            'unsupported field' => ['all', [['field' => 'email'] + $valid]],
            'unknown operator' => ['all', [['operator' => 'before'] + $valid]],
            'wrong match' => ['none', [$valid]],
            'operator is an array' => ['all', [['operator' => []] + $valid]],
            'value is an array' => ['all', [['value' => [1]] + $valid]],
            'fractional orders' => ['all', [['value' => '1.2'] + $valid]],
            'invalid group' => ['all', [['field' => 'group'] + $valid]],
            'days start at one' => ['all', [['field' => 'last_order', 'operator' => 'within'] + $valid]],
            'days are bounded' => ['all', [['field' => 'registered', 'operator' => 'before', 'value' => 36501]]],
            'country must be a code' => ['all', [['field' => 'country', 'value' => 'Germany'] + $valid]],
            'unexpected value' => ['all', [['field' => 'last_order', 'operator' => 'never'] + $valid]],
        ];
    }
}
