<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Model;

use MageOS\AsyncEvents\Model\Config;
use MageOS\Workflows\Api\TriggerSourceInterface;

/**
 * An event reaches workflows once an installed module declares it in
 * async_events.xml. Without that, async-events refuses to deliver it.
 */
class AsyncEventsTriggerSource implements TriggerSourceInterface
{
    public function __construct(
        private readonly Config $asyncEvents
    ) {
    }

    /**
     * @inheritDoc
     */
    public function canFire(string $event): bool
    {
        return $event !== '' && $this->asyncEvents->get($event) !== [];
    }
}
