<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Something that delivers events to workflows (extension point, di.xml pool on
 * MageOS\Workflows\Model\Trigger\TriggerAvailability).
 *
 * @api
 */
interface TriggerSourceInterface
{
    /**
     * Can this installation deliver the event?
     */
    public function canFire(string $event): bool;
}
