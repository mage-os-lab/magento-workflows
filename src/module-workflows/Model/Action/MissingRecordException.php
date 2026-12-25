<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

/**
 * The record a step should work on isn't there: a guest order has no customer,
 * the product of an order item was deleted. Inside a loop that only skips the
 * step for this item, otherwise the run fails with this text.
 */
class MissingRecordException extends \RuntimeException
{
}
