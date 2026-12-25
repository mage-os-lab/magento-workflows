<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Variable;

use MageOS\Workflows\Model\Variable\ValueNames;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class ValueNamesTest extends TestCase
{
    public function testFieldsReadLikePeopleSayThem(): void
    {
        $names = [
            'price_incl_tax' => 'Price with tax',
            'base_row_total_excl_tax' => 'Base row total without tax',
            'qty_ordered' => 'Quantity',
            'color' => 'Color',
        ];
        $this->assertSame($names, array_combine(
            array_keys($names),
            array_map(ValueNames::humanize(...), array_keys($names))
        ));
    }

    public function testResultsAreCalledTheSameEverywhere(): void
    {
        $names = new ValueNames(new StubTriggerRegistry([]));

        $this->assertSame('Note about the decision', $names->get('steps.s6.note'));
        $this->assertSame('Number of results', $names->get('steps.find.count'));
        $this->assertSame('First found: Quantity', $names->get('steps.find.first.qty'));
    }
}
