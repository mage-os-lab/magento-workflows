<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Capability marker: an action that is meaningful when run once over a whole
 * batch (an aggregated workflow's single execution), rather than per entity.
 *
 * An action without it can't be saved in an aggregated workflow (ProfileCheck).
 *
 * Per-entity mutating actions (hold order, set attribute, …) deliberately do
 * NOT implement it — "mutate each item in a batch" is fan-out's territory,
 * not aggregation's.
 *
 * @api
 */
interface BatchCapableActionInterface
{
}
