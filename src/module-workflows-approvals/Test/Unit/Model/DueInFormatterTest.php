<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Model;

use MageOS\WorkflowsApprovals\Model\DueInFormatter;
use PHPUnit\Framework\TestCase;

class DueInFormatterTest extends TestCase
{
    public function testSaysHowMuchTimeIsLeft(): void
    {
        $now = new \DateTimeImmutable('2026-07-05 12:00:00', new \DateTimeZone('UTC'));
        foreach ([
            '2026-07-11 11:58:00' => 'in 6 days',
            '2026-07-06 12:00:00' => 'in 24 hours',
            '2026-07-05 14:00:00' => 'in 2 hours',
            '2026-07-05 13:00:00' => 'in 1 hour',
            '2026-07-05 12:20:00' => 'in 20 minutes',
            '2026-07-05 12:00:10' => 'in 1 minute',
            '2026-07-05 12:00:00' => 'Time is up',
            '2026-07-01 09:00:00' => 'Time is up',
            'not-a-date' => '',
            '' => '',
        ] as $dueAt => $expected) {
            $this->assertSame($expected, (new DueInFormatter())->format($dueAt, $now));
        }
        $this->assertSame('', (new DueInFormatter())->format(null, $now));
    }
}
