<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Test\Unit\Action\Data;

use MageOS\Workflows\Model\Search\SearchException;
use MageOS\WorkflowsSales\Action\Data\SalesComparison;
use PHPUnit\Framework\TestCase;

class SalesComparisonTest extends TestCase
{
    public function testTheDayCountIncludesBothEndsAndIgnoresTheLengthOfALocalDay(): void
    {
        $mode = ['comparison' => 'previous_period'];
        $this->assertSame(['2024-03-27', '2024-03-29'], SalesComparison::dates($mode, '2024-03-30', '2024-04-01'));
        $this->assertSame(['2024-02-29', '2024-02-29'], SalesComparison::dates($mode, '2024-03-01', '2024-03-01'));
        $this->assertSame(['2023-12-25', '2023-12-31'], SalesComparison::dates($mode, '2024-01-01', '2024-01-07'));
    }

    public function testThePreviousMonthIsACalendarMonthAndLeapDayStaysInFebruary(): void
    {
        $month = ['comparison' => 'previous_month'];
        $this->assertSame(['2024-02-01', '2024-02-29'], SalesComparison::dates($month, '2024-03-31', '2024-04-07'));
        $this->assertSame(['2023-12-01', '2023-12-31'], SalesComparison::dates($month, '2024-01-01', '2024-01-31'));
        $year = ['comparison' => 'previous_year'];
        $this->assertSame(['2023-02-01', '2023-02-28'], SalesComparison::dates($year, '2024-02-01', '2024-02-29'));
        $this->assertSame(['2023-02-28', '2023-03-05'], SalesComparison::dates($year, '2024-02-29', '2024-03-05'));
    }

    public function testDatesAreCheckedAtTheFieldAndAgainAfterAnExpressionIsResolved(): void
    {
        $config = ['comparison' => 'custom', 'comparison_from' => '2024-02-28', 'comparison_to' => '2024-02-29'];
        $this->assertSame([], SalesComparison::problems($config, true));
        $this->assertSame(['2024-02-28', '2024-02-29'], SalesComparison::dates($config, '2024-02-28', '2024-03-05'));
        foreach (['2024-02-30', '2024-02-27', '2024-2-29', [], ''] as $bad) {
            $errors = SalesComparison::problems(['comparison_to' => $bad] + $config, true);
            $this->assertArrayHasKey('comparison_to', $errors);
        }
        foreach (['other', 0, ['custom']] as $bad) {
            $this->assertArrayHasKey('comparison', SalesComparison::problems(['comparison' => $bad], true));
        }
        $dynamic = ['comparison_to' => '{{ steps.date.to }}'] + $config;
        $this->assertSame([], SalesComparison::problems($dynamic, true));
        $this->assertArrayHasKey('comparison_to', SalesComparison::problems($dynamic, false));
        $this->expectException(SearchException::class);
        SalesComparison::dates(['comparison_to' => 'never'] + $config, '2024-02-28', '2024-03-05');
    }

    public function testUncomparedReportsStillAcceptRelativeDatesAndIgnoreHiddenFields(): void
    {
        $config = ['period' => 'custom', 'from' => '-30 days', 'to' => 'today', 'comparison_to' => 'ignored'];
        $this->assertNull(SalesComparison::dates($config, '-30 days', 'today'));
        $this->assertNull(SalesComparison::dates(['comparison' => 'none'] + $config, '-30 days', 'today'));
        $this->assertArrayHasKey('from', SalesComparison::problems(['comparison' => 'previous_period'] + $config, true));
    }
}
