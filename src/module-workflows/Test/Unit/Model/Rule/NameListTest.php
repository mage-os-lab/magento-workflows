<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Rule;

use MageOS\Workflows\Model\Rule\NameList;
use PHPUnit\Framework\TestCase;

class NameListTest extends TestCase
{
    public function testComparesWithoutRegardToCaseAndOrder(): void
    {
        foreach ([
            [true, 'VIP, Gift wrap', NameList::ANY, 'new,vip'],
            [false, 'VIP', NameList::ANY, 'vi'],
            [false, '', NameList::ANY, 'vip'],
            [true, ['VIP', 'New', '2026'], NameList::ALL, 'new, vip, 2026, VIP'],
            [false, 'VIP', NameList::ALL, 'new, vip'],
            [true, 'Uber', NameList::NONE, 'Über'],
            [false, 'ÜBER', NameList::NONE, 'über'],
            [true, null, NameList::NONE, 'vip'],
        ] as [$expected, $actual, $operator, $names]) {
            $this->assertSame($expected, NameList::matches($actual, $operator, $names), json_encode([$actual, $names]));
        }
    }

    public function testNothingToCompareWith(): void
    {
        $this->assertFalse(NameList::matches('VIP', NameList::ANY, ''));
        $this->assertFalse(NameList::matches('VIP', NameList::ALL, ' ,'));
        $this->assertFalse(NameList::matches('VIP', NameList::NONE, null));
        $this->assertFalse(NameList::matches('VIP', '==', 'VIP'));
    }
}
