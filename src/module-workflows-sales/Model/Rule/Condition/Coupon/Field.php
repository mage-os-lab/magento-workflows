<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Condition\Coupon;

use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;

class Field extends AbstractField
{
    public const ENTITY_TYPE = 'salesrule_coupon';

    protected const INPUT_TYPES = [
        'entity_id' => 'numeric',
        'rule_id' => 'numeric',
        'usage_limit' => 'numeric',
        'usage_per_customer' => 'numeric',
        'times_used' => 'numeric',
        'expiration_date' => 'date',
        'created_at' => 'date',
    ];
}
