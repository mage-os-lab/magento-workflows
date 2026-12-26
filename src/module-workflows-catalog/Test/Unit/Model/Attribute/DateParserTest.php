<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Model\Attribute;

use Magento\Framework\Exception\LocalizedException;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\CatalogFixture;
use PHPUnit\Framework\TestCase;

class DateParserTest extends TestCase
{
    public function testDatesAndTimeSpansAreRead(): void
    {
        $parser = (new CatalogFixture())->dateParser();
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin'));

        $this->assertSame('2026-12-24', $parser->parse('2026-12-24', 0));
        $this->assertSame('2026-12-24', $parser->parse('2026-12-24 10:30:00', 0));
        $this->assertSame('2026-12-24 10:30:00', $parser->parse('2026-12-24 10:30:00', 0, 'Y-m-d H:i:s'));
        $this->assertSame($today->format('Y-m-d'), $parser->parse('today', 0));
        $this->assertSame($today->modify('+14 days')->format('Y-m-d'), $parser->parse('+14 days', 0));
    }

    public function testAnythingElseIsRefused(): void
    {
        foreach (['2026-02-31', '24.12.2026', '12/24/2026', 'x', 'next friday', '+2', '2026-12-24 25:00'] as $value) {
            try {
                $read = (new CatalogFixture())->dateParser()->parse($value, 0);
            } catch (LocalizedException $e) {
                $read = null;
            }
            $this->assertNull($read, $value);
        }
    }
}
