<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Test\Unit\Stub;

use MageOS\WorkflowsScheduler\Model\ScheduleStore;

class FixedScheduleStore extends ScheduleStore
{
    public function __construct(public string $timezone = 'Europe/Berlin', private readonly int $storeId = 0)
    {
    }

    public function getStoreId(array $websiteIds): int
    {
        return $this->storeId;
    }

    public function getTimezone(array $websiteIds): \DateTimeZone
    {
        return new \DateTimeZone($this->timezone);
    }
}
