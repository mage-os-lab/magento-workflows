<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Rule;

use MageOS\Workflows\Model\Rule\ValueComparator;
use MageOS\Workflows\Model\Text\ShopFormat;
use PHPUnit\Framework\TestCase;

class ValueComparatorTest extends TestCase
{
    public function testComparisons(): void
    {
        $items = [['sku' => '24-MB01', 'qty' => 2], ['sku' => '24-MB02', 'qty' => 1]];
        $cases = [
            // numbers
            [true, '99.9900', '==', '99.99'], [true, 0.1 + 0.2, '==', '0.3'], [true, '10', '>', '9'],
            [true, '9', '<=', '9.0'], [false, 'abc', '>', '5'], [false, '5', '>', 'abc'], [true, 3, '>=', '3'],
            [false, '', '<', '5'], [false, null, '<', '5'], [false, '5', '<', ''],
            // text
            [true, 'Processing', '==', 'processing'], [true, 'a', '!=', 'b'], [true, 'Berlin Mitte', '{}', 'mitte'],
            [true, 'Berlin', '!{}', 'Hamburg'], [false, 'Berlin', '{}', ''],
            [true, 'DE', '()', 'AT, DE,CH'], [false, 'FR', '()', 'AT, DE'], [true, 'FR', '!()', 'AT, DE'],
            // SKUs and postcodes that look like numbers
            [false, '0123', '==', '123'], [true, '0123', '==', '0123'], [false, '123', '==', '0123'],
            [false, '12E3', '==', '12000'], [true, '12e3', '==', '12E3'], [false, '01067', '()', '1067'],
            [false, [['sku' => '007']], '{}', '7'], [true, '0.50', '==', '.5'], [true, 5, '==', '05'],
            [true, '000000012', '>', '11'],
            // dates
            [true, '2026-12-24 13:00:00', '==', '2026-12-24'], [true, '2026-12-24 13:00:00', '>', '2026-12-24 12:59:59'],
            [false, '2026-12-24 13:00:00', '>', '2026-12-24'], [true, '2020-01-01 00:00:00', '<', '-30 days'],
            [true, gmdate('Y-m-d H:i:s'), '>', '-1 hour'],
            // lists
            [true, $items, '{}', '24-mb02'], [false, $items, '{}', '24-MB03'], [true, ['a', 'b'], '{}', 'b'],
            [true, $items, '()', 'x, 24-MB01'], [false, $items, '==', '1'],
            // missing and unknown
            [true, null, '!=', 'x'], [true, null, '!()', 'x'], [false, null, '==', ''], [false, 'x', '~', 'x'],
            [true, true, '==', '1'], [true, false, '==', '0'],
        ];
        $comparator = new ValueComparator();
        foreach ($cases as [$expected, $actual, $operator, $value]) {
            $this->assertSame(
                $expected,
                $comparator->matches($actual, $operator, $value),
                json_encode($actual) . " $operator $value"
            );
        }
    }

    public function testADayIsADayOfTheShop(): void
    {
        $comparator = new ValueComparator(new ShopFormat(new \DateTimeZone('Europe/Berlin')));
        $this->assertTrue($comparator->matches('2026-12-20 23:30:00', '==', '2026-12-21'));
        $this->assertTrue($comparator->matches('2026-12-20', '==', '2026-12-20'));
        $this->assertTrue($comparator->matches('2026-10-25 01:30:00', '>', '2026-10-25 00:45:00'), 'Winter time');
    }

    public function testEmpty(): void
    {
        $comparator = new ValueComparator();
        foreach ([null, '', ' ', []] as $value) {
            $this->assertTrue($comparator->isEmpty($value));
        }
        foreach ([0, '0', false, [[]], 'x'] as $value) {
            $this->assertFalse($comparator->isEmpty($value));
        }
    }
}
