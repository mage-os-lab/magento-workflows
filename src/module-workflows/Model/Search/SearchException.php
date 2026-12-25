<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Search;

/**
 * A search that can't run as it is set up. The message is for the merchant.
 */
class SearchException extends \InvalidArgumentException
{
}
