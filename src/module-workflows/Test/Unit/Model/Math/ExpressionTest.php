<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Math;

use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Math\Expression;
use MageOS\Workflows\Model\Text\ShopFormat;
use PHPUnit\Framework\TestCase;

class ExpressionTest extends TestCase
{
    public function testDaysAreDaysOfTheShop(): void
    {
        $expression = new Expression(new Decimal());
        $zone = new \DateTimeZone('Pacific/Auckland');
        $auckland = new ShopFormat($zone);
        $this->assertSame(
            (new \DateTimeImmutable('now', $zone))->format('Y-m-d'),
            $expression->calculate('today()', $auckland)
        );
        // 11:30 UTC is already the next day there
        $this->assertSame('0', $expression->calculate('days_between("2026-12-23 11:30:00", "2026-12-24")', $auckland));
        $this->assertSame('1', $expression->calculate('days_between("2026-12-23 10:30:00", "2026-12-24 12:00:00")', $auckland));
        // The clock changes in between, the hour stays the same for the shop
        $berlin = new ShopFormat(new \DateTimeZone('Europe/Berlin'));
        $this->assertSame('2026-03-29 08:00:00', $expression->calculate('add_days("2026-03-28 09:00:00", 1)', $berlin));
    }

    public function testResults(): void
    {
        $expression = new Expression(new Decimal());
        $cases = [
            '0.1 + 0.2' => '0.3',
            '2 + 3 * 4' => '14',
            '(2 + 3) * -4' => '-20',
            '10 - 3 - 2' => '5',
            '(39.00 - 5) * 10%' => '3.4',
            '100 - 10%' => '90',
            '100 * 10% + 5' => '15',
            '19.99 * 3' => '59.97',
            'round(10 / 3, 2)' => '3.33',
            'round(1.005, 2)' => '1.01',
            'round(-2.5)' => '-3',
            'floor(-2.5)' => '-3',
            'ceil(2.1)' => '3',
            'min(3, 1, 2) + max(3, 1, 2)' => '4',
            'mod(10, 3)' => '1',
            'if(0 = 0, 0, 1 / 0)' => '0',
            'if("Gold" == "gold" and 3 > 2, "yes", \'no\')' => 'yes',
            '3 > 5' => '0',
            'days_between("2026-12-01", "2026-12-24")' => '23',
            'add_days("2026-12-30", 3)' => '2027-01-02',
            'today()' => gmdate('Y-m-d'),
        ];
        foreach ($cases as $text => $result) {
            $this->assertSame($result, $expression->calculate($text), $text);
        }
    }

    public function testAPlaceholderNeedsNoQuotes(): void
    {
        foreach ([
            '"{{ trigger.status }}" = "x"' => '{{ trigger.status }} = "x"',
            '\'{{ trigger.a | default: "b" }}\' = "x"' => '{{ trigger.a | default: "b" }} = "x"',
            '"a {{ trigger.a }}" = "x"' => '"a {{ trigger.a }}" = "x"',
        ] as $expression => $expected) {
            $this->assertSame($expected, Expression::unquotePlaceholders($expression));
        }
    }

    public function testReadingACalculationDoesNotDoIt(): void
    {
        $expression = new Expression(new Decimal());
        $this->assertTrue($expression->parse('"a customer" / 0') instanceof \Closure);
    }

    public function testEverythingElseIsRefusedWithAReason(): void
    {
        $expression = new Expression(new Decimal());
        foreach (['', '1 +', '(1', '1 2', '1 / 0', '"a" + 1', '"" + 1', '$x', '`ls`', 'system("ls")', 'a.b', '1; 2',
            'round(1, 2, 3)', 'add_days("x", 1)', str_repeat('(', 60) . '1', str_repeat('1+', 3000) . '1'] as $text) {
            try {
                $expression->calculate($text);
                $this->fail('Must be refused: ' . $text);
            } catch (\InvalidArgumentException $e) {
                $this->assertTrue($e->getMessage() !== '');
            }
        }
    }
}
