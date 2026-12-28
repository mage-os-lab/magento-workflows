<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Condition\Quote;

use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\WorkflowsSales\Model\Search\SalesOptions;

/**
 * Quote (cart) attribute condition over common flat quote columns.
 *
 * Snapshot-servable when the trigger payload carries the flat quote shape;
 * anything missing falls back to phase-2 hydration via
 * AbstractWorkflowCondition (QuoteHydrator through CartRepositoryInterface).
 */
class Attribute extends AbstractWorkflowCondition
{
    /**
     * attribute code => label (flat quote columns)
     */
    private const ATTRIBUTES = [
        'grand_total' => 'Cart Total',
        'base_grand_total' => 'Cart Total (Base Currency)',
        'subtotal' => 'Subtotal',
        'items_count' => 'Number of Products',
        'items_qty' => 'Number of Items',
        'customer_email' => 'Customer Email',
        'customer_is_guest' => 'Is Guest',
        'store_id' => 'Store View',
        'coupon_code' => 'Coupon Code',
        'created_at' => 'Created',
        'updated_at' => 'Last Change',
        'quote_currency_code' => 'Currency',
    ];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly SalesOptions $salesOptions,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(self::class);
    }

    /**
     * @return $this
     */
    public function loadAttributeOptions()
    {
        $attributes = [];
        foreach (self::ATTRIBUTES as $code => $label) {
            $attributes[$code] = __($label);
        }
        $this->setAttributeOption($attributes);
        return $this;
    }

    /**
     * @return string
     */
    public function getInputType()
    {
        return match ((string)$this->getAttribute()) {
            'grand_total', 'base_grand_total', 'subtotal', 'items_count', 'items_qty' => 'numeric',
            'created_at', 'updated_at' => 'date',
            'customer_is_guest' => 'boolean',
            'store_id', 'quote_currency_code' => 'select',
            default => 'string',
        };
    }

    /**
     * @return string
     */
    public function getValueElementType()
    {
        return match ($this->getInputType()) {
            'date' => 'date',
            'select', 'boolean' => 'select',
            default => 'text',
        };
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getValueSelectOptions()
    {
        if (!$this->hasData('value_select_options')) {
            $options = match ((string)$this->getAttribute()) {
                'store_id' => $this->salesOptions->getStores(),
                'quote_currency_code' => $this->salesOptions->getCurrencies(),
                'customer_is_guest' => [
                    ['value' => 1, 'label' => __('Yes')],
                    ['value' => 0, 'label' => __('No')],
                ],
                default => [],
            };
            $this->setData('value_select_options', $options);
        }
        return $this->getData('value_select_options');
    }
}
