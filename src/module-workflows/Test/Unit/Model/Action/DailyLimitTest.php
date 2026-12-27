<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Action;

use MageOS\Workflows\Model\Action\DailyLimit;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use PHPUnit\Framework\TestCase;

class DailyLimitTest extends TestCase
{
    public function testTheDatabaseDecidesWhetherItStillFits(): void
    {
        $resource = new RecordingResourceConnection();
        $limit = new DailyLimit($resource, new StubTimezone('Pacific/Kiritimati'));
        $today = (new \DateTime('now', new \DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d');

        $this->assertTrue($limit->take('gift_card', 25.5, 1000));
        [$table, $data, $where] = $resource->updates[0];
        $this->assertSame('mageos_workflow_daily_use', $table);
        $this->assertSame('used + \'25.5000\'', (string) $data['used']);
        $this->assertSame(['code = ?' => 'gift_card', 'day = ?' => $today, 'used <= ?' => '974.5000'], $where);

        $resource->affected = [0];
        $this->assertFalse($limit->take('gift_card', 25.5, 1000), 'no row had enough left');
        $this->assertFalse($limit->take('gift_card', 1001, 1000));
        $this->assertCount(2, $resource->updates);
    }
}
