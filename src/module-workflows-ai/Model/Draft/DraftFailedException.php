<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use Magento\Framework\Exception\LocalizedException;

/**
 * There is no workflow for this description. The message says what to do.
 */
class DraftFailedException extends LocalizedException
{
}
