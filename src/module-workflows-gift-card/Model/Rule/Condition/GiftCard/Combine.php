<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model\Rule\Condition\GiftCard;

use MageOS\Workflows\Model\Rule\Condition\Record\AbstractCombine;

class Combine extends AbstractCombine
{
    protected const FIELD_CLASS = Field::class;
}
