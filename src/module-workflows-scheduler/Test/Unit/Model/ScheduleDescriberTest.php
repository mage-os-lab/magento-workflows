<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Model;

use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\WorkflowsScheduler\Model\ScheduleDescriber;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FixedScheduleStore;
use PHPUnit\Framework\TestCase;

if (!class_exists(\Cron\CronExpression::class)) {
    require_once __DIR__ . '/../../../../../dev/tests/shims/Cron/CronExpression.php';
}

class ScheduleDescriberTest extends TestCase
{
    public function testDescribesSchedulesInPlainWords(): void
    {
        $descriptions = [
            '{"rules":[{"every":"once","date":"2026-12-24","at":"09:00"}]}' => 'Once on Dec 24, 2026 at 9:00 AM',
            '{"rules":[{"every":"hour","minute":5}]}' => 'Every hour at minute 05',
            '{"rules":[{"every":"hour","interval":6}]}' => 'Every 6 hours at minute 00',
            '{"rules":[{"every":"day","at":"09:00"}]}' => 'Every day at 9:00 AM',
            '{"rules":[{"every":"day","at":"09:00","interval":3,"date":"2027-01-04"}],"until":"2027-01-31"}'
                => 'Every 3 days at 9:00 AM, from Jan 4, 2027, until Jan 31, 2027',
            '{"rules":[{"every":"week","at":"09:00","days":[5,1,3]}]}'
                => 'Every Monday, Wednesday and Friday at 9:00 AM',
            '{"rules":[{"every":"week","at":"09:00","days":[1],"interval":2}]}' => 'Every 2 weeks on Monday at 9:00 AM',
            '{"rules":[{"every":"month","at":"08:00","day_of_month":1}]}' => 'Every month on day 1 at 8:00 AM',
            '{"rules":[{"every":"month","at":"08:00","day_of_month":31}]}'
                => 'Every month on day 31 or the last day at 8:00 AM',
            '{"rules":[{"every":"day","at":"09:00"},{"every":"day","at":"18:00"}]}'
                => 'Every day at 9:00 AM, and every day at 6:00 PM',
            '0 9 * * *' => 'Every day at 9:00 AM',
            '15 * * * *' => 'Every hour at minute 15',
            '{"rules":[{"every":"week","at":"08:00","days":[1,2,3,4,5]}]}' => 'Every weekday at 8:00 AM',
            '{"rules":[{"every":"week","at":"08:00","days":[1,2,3,4,5,6,7]}]}' => 'Every day at 8:00 AM',
            '0 8 * * 1-5' => 'Every weekday at 8:00 AM',
            '0 8 * * 1,2,3,4,5' => 'Every weekday at 8:00 AM',
            '0 8 * * 0-6' => 'Every day at 8:00 AM',
            '30 8 * * 1,5' => 'Every Monday and Friday at 8:30 AM',
            '0 6 1 * *' => 'Every month on day 1 at 6:00 AM',
            '*/1 * * * *' => 'Every minute',
            '*/10 * * * *' => 'Every 10 minutes',
            '0 9 1-7 * 1' => 'On the schedule "0 9 1-7 * 1"',
            'broken' => 'On a schedule',
        ];
        $english = new class extends StubTimezone {
            public function formatDateTime(
                $date,
                $dateType = 3,
                $timeType = 3,
                $locale = null,
                $timezone = null,
                $pattern = null
            ) {
                $text = (string) (new \IntlDateFormatter('en_US', $dateType, $timeType, $timezone))->format($date);

                return str_replace("\u{202F}", ' ', $text);
            }
        };
        $describer = new ScheduleDescriber(new FixedScheduleStore(), $english);
        foreach ($descriptions as $triggerRef => $description) {
            $this->assertSame($description, $describer->describe($triggerRef));
        }
    }

    public function testTheNextStartIsInTheTimeZoneOfTheStore(): void
    {
        $describer = new ScheduleDescriber(new FixedScheduleStore('Asia/Tokyo'), new StubTimezone());
        $next = $describer->getNextStart('30 7 * * *', []);

        $this->assertSame('07:30 Asia/Tokyo', $next?->format('H:i e'));
        $this->assertTrue($next > new \DateTimeImmutable());
        $this->assertNull($describer->getNextStart('broken', []));
        $this->assertNull(
            $describer->getNextStart('{"rules":[{"every":"once","date":"2020-01-01","at":"09:00"}]}', [])
        );
    }
}
