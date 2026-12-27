<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Model;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Action\DailyLimit;
use PHPUnit\Framework\TestCase;

class DailyLimitTest extends TestCase
{
    /**
     * @magentoDbIsolation enabled
     */
    public function testNothingIsTakenOverTheLimitAndEveryCodeCountsOnItsOwn(): void
    {
        $limit = Bootstrap::getObjectManager()->create(DailyLimit::class);

        self::assertTrue($limit->take('test_a', 60.1, 100.2));
        self::assertFalse($limit->take('test_a', 40.11, 100.2));
        self::assertTrue($limit->take('test_a', 40.1, 100.2), 'Exactly the rest is allowed');
        self::assertFalse($limit->take('test_a', 0.01, 100.2));
        self::assertTrue($limit->take('test_b', 1, 1));
    }
}
