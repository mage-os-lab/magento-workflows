<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace Magento\SalesRule\Api\Data;

/**
 * Standalone-runner shim: the kinds of discounts
 */
interface RuleInterface
{
    public const DISCOUNT_ACTION_BY_PERCENT = 'by_percent';
    public const DISCOUNT_ACTION_FIXED_AMOUNT = 'by_fixed';
    public const DISCOUNT_ACTION_FIXED_AMOUNT_FOR_CART = 'cart_fixed';
}
