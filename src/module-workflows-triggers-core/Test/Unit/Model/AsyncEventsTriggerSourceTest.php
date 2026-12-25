<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Unit\Model;

use MageOS\AsyncEvents\Model\Config;
use MageOS\WorkflowsTriggersCore\Model\AsyncEventsTriggerSource;
use PHPUnit\Framework\TestCase;

class AsyncEventsTriggerSourceTest extends TestCase
{
    public function testOnlyDeclaredEventsCanFire(): void
    {
        $config = new class extends Config {
            public function __construct()
            {
            }

            public function get(string $key): array
            {
                return $key === 'sales.order.created' ? ['class' => 'Some\Service', 'method' => 'get'] : [];
            }
        };
        $source = new AsyncEventsTriggerSource($config);

        $this->assertTrue($source->canFire('sales.order.created'));
        $this->assertFalse($source->canFire('sales.order.never_declared'));
        $this->assertFalse($source->canFire(''));
    }
}
