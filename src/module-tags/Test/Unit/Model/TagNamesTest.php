<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Model;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Tags\Model\TagNames;
use PHPUnit\Framework\TestCase;

class TagNamesTest extends TestCase
{
    private TagNames $names;

    public function setUp(): void
    {
        $this->names = new TagNames();
    }

    public function testTheFirstSpellingWins(): void
    {
        $this->assertSame(
            ['vip' => 'VIP', 'large order' => 'Large order'],
            $this->names->clean(['VIP', 'vip', '', "  Large\u{00A0}\n order\u{200B} ", ' '])
        );
    }

    public function testAccentsMakeADifference(): void
    {
        // The last one is a "u" with a separate accent
        $this->assertSame(
            ['über' => 'Über', 'uber' => 'Uber'],
            $this->names->clean(['Über', 'Uber', "u\u{0308}ber"])
        );
    }

    public function testParsesATextWithCommas(): void
    {
        $this->assertSame(['a' => 'A', 'b c' => 'b c'], $this->names->parse('A, b c,, a'));
        $this->assertSame([], $this->names->parse(' , '));
    }

    public function testRefusesWhatCannotBeATag(): void
    {
        foreach ([['a,b'], [str_repeat('x', 61)], ["\xff"], [['VIP']]] as $names) {
            try {
                $this->names->clean($names);
            } catch (LocalizedException) {
                continue;
            }
            $this->fail('Accepted ' . json_encode($names, JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
        $this->assertSame(1, count($this->names->clean([str_repeat('ü', 60)])));
    }
}
