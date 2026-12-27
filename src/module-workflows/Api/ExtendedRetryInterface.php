<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * An action can offer a longer wait between attempts. The engine only honors
 * the literal choice on this step, never a value taken from a record or response.
 *
 * @api
 */
interface ExtendedRetryInterface
{
    public const RETRY_WINDOW = 'retry_window';
    public const RETRY_DAY = 'day';
}
