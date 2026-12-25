<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Execution;

use MageOS\Workflows\Model\Execution\ShortResult;
use PHPUnit\Framework\TestCase;

class ShortResultTest extends TestCase
{
    public function testAListKeepsItsFirstEntries(): void
    {
        $short = (new ShortResult())->get(['ids' => range(1, 100), 'ten' => range(1, 10), 'count' => 100]);

        $this->assertSame([1, 2, 3, 4, 5, 6, 7, 8, 9, 'and 91 more'], $short['ids']);
        $this->assertSame(range(1, 10), $short['ten']);
        $this->assertSame(100, $short['count']);
    }

    public function testATextNeverEndsInTheMiddleOfAWord(): void
    {
        $text = str_repeat('a', 180) . ' somebody.with.a.long.name@example.com and more';

        $this->assertSame(['text' => str_repeat('a', 180) . ' …'], (new ShortResult())->get(['text' => $text]));
        $this->assertSame(['text' => '…'], (new ShortResult())->get(['text' => str_repeat('ä', 201)]));
    }

    public function testAnAnswerWithHundredsOfFieldsKeepsTheSingleValues(): void
    {
        $fields = array_fill_keys(array_map(static fn (int $i): string => 'field_' . $i, range(1, 500)), 'some value');

        $this->assertSame(
            ['status_code' => 200],
            (new ShortResult())->get(['status_code' => 200, 'body' => ['data' => $fields]])
        );
        $this->assertSame(['count' => 2], (new ShortResult())->getSingleValues(['items' => [1, 2], 'count' => 2]));
    }
}
