<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Report;

use MageOS\Workflows\Model\Report\Ranking;
use PHPUnit\Framework\TestCase;

class RankingTest extends TestCase
{
    public function testOnlyKnownGroupsMetricsAndSmallWholeLimitsAreAccepted(): void
    {
        $check = static fn (array $config): array => Ranking::problems($config, ['day' => 'Day'], ['orders' => 'Orders']);
        self::assertSame([], $check([]));
        self::assertSame([], $check(['sort' => 'key', 'limit' => '100', 'direction' => 'asc']));
        foreach (['0', '-1', true, 101, '10.5', '12a', [], '{{ trigger.value }}'] as $limit) {
            self::assertArrayHasKey('limit', $check(['limit' => $limit]));
        }
        foreach (['group_by' => 'unknown', 'sort' => 'unavailable', 'direction' => ['asc']] as $name => $value) {
            self::assertArrayHasKey($name, $check([$name => $value]));
        }
    }

    public function testReturnedRowsAndMatchCountRemainDistinct(): void
    {
        $output = Ranking::output([['orders' => 6]], 16);
        self::assertSame(1, $output['count']);
        self::assertSame(16, $output['total']);
        self::assertTrue($output['has_more']);
        self::assertFalse(Ranking::output([], 0)['has_more']);
    }
}
