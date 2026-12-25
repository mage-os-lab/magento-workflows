<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Condition\SalesRule;

use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;
use MageOS\WorkflowsSales\Model\Search\CartPriceRuleSource;

class Field extends AbstractField
{
    public const ENTITY_TYPE = 'salesrule';

    protected const INPUT_TYPES = [
        'entity_id' => 'numeric',
        'is_active' => 'boolean',
        'from_date' => 'date',
        'to_date' => 'date',
        'discount_amount' => 'numeric',
        'uses_per_customer' => 'numeric',
        'simple_action' => 'select',
    ];

    /**
     * 10 can be 10%
     */
    public function isMoney(): bool
    {
        return $this->getAttribute() !== 'discount_amount' && parent::isMoney();
    }

    protected function getChoices(string $field): array
    {
        return CartPriceRuleSource::getActions();
    }
}
