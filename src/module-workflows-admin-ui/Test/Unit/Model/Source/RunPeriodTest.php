<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model\Source;

use MageOS\WorkflowsAdminUi\Model\Source\RunPeriod;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use PHPUnit\Framework\TestCase;

class RunPeriodTest extends TestCase
{
    public function testTodayStartsAtMidnightInTheShop(): void
    {
        $start = new \DateTime((string) $this->getStart(RunPeriod::TODAY), new \DateTimeZone('UTC'));
        $start->setTimezone(new \DateTimeZone('Pacific/Auckland'));

        $this->assertSame('00:00:00', $start->format('H:i:s'));
        $this->assertTrue($start->getTimestamp() <= time() && $start->getTimestamp() > time() - 25 * 3600);
    }

    public function testAWeekIsSevenDays(): void
    {
        $this->assertSame(gmdate('Y-m-d', time() - 7 * 86400), substr((string) $this->getStart(RunPeriod::WEEK), 0, 10));
    }

    public function testUnknownPeriodsDontFilter(): void
    {
        $this->assertNull($this->getStart('1 OR 1=1'));
    }

    private function getStart(string $period): ?string
    {
        return (new RunPeriod(new StubTimezone('Pacific/Auckland')))->getStart($period);
    }
}
