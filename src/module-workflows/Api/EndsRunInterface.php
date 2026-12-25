<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * Marks an action whose failure always ends the run, also inside a loop where
 * other failures only skip the current item.
 *
 * @api
 */
interface EndsRunInterface
{
}
