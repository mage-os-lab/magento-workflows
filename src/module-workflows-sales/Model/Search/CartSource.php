<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Search;

use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class CartSource extends RecordSource
{
    public function __construct(
        private readonly SalesOptions $options
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Carts');
    }

    public function getDescription(): string
    {
        return (string) __('Finds open carts with products in them, for example by customer or total.');
    }

    public function getRecordType(): string
    {
        return HydrationProviderInterface::TYPE_QUOTE;
    }

    public function getTable(): string
    {
        return 'quote';
    }

    public function getConnectionName(): string
    {
        return 'checkout';
    }

    public function getAclResource(): string
    {
        return 'Magento_Cart::manage';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id'];
    }

    /**
     * Carts that became an order stay in the table, and so do empty ones
     */
    public function getFilter(): ?string
    {
        return 'main.is_active = 1 AND main.items_count > 0';
    }

    public function getFields(): array
    {
        return [
            'entity_id' => Field::number((string) __('Cart ID'), 'main.entity_id'),
            'created_at' => Field::date((string) __('Created'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
            'grand_total' => Field::number((string) __('Cart Total'), 'main.grand_total'),
            'base_grand_total' => Field::number((string) __('Cart Total (Base Currency)'), 'main.base_grand_total'),
            'subtotal' => Field::number((string) __('Subtotal'), 'main.subtotal'),
            'quote_currency_code' => Field::select(
                (string) __('Currency'),
                'main.quote_currency_code',
                $this->options->getCurrencies(...)
            ),
            'items_count' => Field::number((string) __('Number of Products'), 'main.items_count'),
            'items_qty' => Field::number((string) __('Number of Items'), 'main.items_qty'),
            'sku' => Field::related(
                (string) __('SKU of a Product in the Cart'),
                'main.entity_id',
                'quote_item',
                'quote_id',
                'sku'
            ),
            'customer_id' => Field::number((string) __('Customer ID'), 'main.customer_id'),
            'customer_email' => Field::text((string) __('Customer Email'), 'main.customer_email'),
            'customer_firstname' => Field::text((string) __('Customer First Name'), 'main.customer_firstname'),
            'customer_lastname' => Field::text((string) __('Customer Last Name'), 'main.customer_lastname'),
            'customer_group_id' => Field::select(
                (string) __('Customer Group'),
                'main.customer_group_id',
                $this->options->getCustomerGroups(...)
            ),
            'customer_is_guest' => Field::boolean((string) __('Is Guest'), 'main.customer_is_guest'),
            'store_id' => Field::select((string) __('Store View'), 'main.store_id', $this->options->getStores(...)),
            'coupon_code' => Field::text((string) __('Coupon Code'), 'main.coupon_code'),
        ];
    }
}
