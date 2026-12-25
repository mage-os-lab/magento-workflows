<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Text;

/**
 * A text with conditions or repeats that can't be used. The message is meant
 * for the merchant.
 */
class TextException extends \InvalidArgumentException
{
}
