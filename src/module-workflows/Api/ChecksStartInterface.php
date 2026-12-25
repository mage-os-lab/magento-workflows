<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * The records of a trigger implement this when the trigger only starts for some of them: a
 * cart that was ordered is no longer abandoned. A test says so instead of promising a run.
 *
 * @api
 */
interface ChecksStartInterface extends TriggerRecordsInterface
{
    /**
     * Why the trigger wouldn't start with this record, as a sentence, or null when it would
     */
    public function getObstacle(int $entityId): ?string;
}
