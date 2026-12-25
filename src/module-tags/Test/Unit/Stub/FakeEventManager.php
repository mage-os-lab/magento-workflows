<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Stub;

use Magento\Framework\Event\ManagerInterface;

class FakeEventManager implements ManagerInterface
{
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    public array $events = [];

    public function dispatch($eventName, array $data = [])
    {
        $this->events[] = [$eventName, $data];
    }
}
