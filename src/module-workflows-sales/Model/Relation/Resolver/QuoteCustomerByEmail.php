<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Relation\Resolver;

use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * The customer account with the email address of a cart
 */
class QuoteCustomerByEmail extends AbstractCustomerByEmail
{
    public function getCode(): string
    {
        return 'quote.customer_by_email';
    }

    public function getLabel(): string
    {
        return (string) __('a customer account matching the cart email');
    }

    public function getSourceEntityType(): string
    {
        return HydrationProviderInterface::TYPE_QUOTE;
    }
}
