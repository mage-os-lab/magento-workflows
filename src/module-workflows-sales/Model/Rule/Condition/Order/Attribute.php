<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Condition\Order;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCondition;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\SuggestsValuesInterface;
use MageOS\WorkflowsSales\Model\Search\SalesOptions;

/**
 * Conditions on the columns of an order, and on what other classes add with an
 * AggregateProviderInterface, such as can_ship.
 *
 * applied_rule_ids is stored as "1,4,7" and compared as a list. An order without a
 * rule has an empty list: "is one of" is false for it, "is not one of" is true.
 */
class Attribute extends AbstractWorkflowCondition implements SuggestsValuesInterface
{
    /**
     * attribute code => label (flat sales_order columns + derived payment_method)
     */
    private const ATTRIBUTES = [
        'status' => 'Order Status',
        'state' => 'Order State',
        'grand_total' => 'Order Total',
        'subtotal' => 'Subtotal',
        'total_qty_ordered' => 'Number of Items',
        'customer_group_id' => 'Customer Group',
        'store_id' => 'Store View',
        'payment_method' => 'Payment Method',
        'shipping_method' => 'Shipping Method',
        'customer_email' => 'Customer Email',
        'coupon_code' => 'Coupon Code',
        'weight' => 'Weight',
        'created_at' => 'Order Date',
        'order_currency_code' => 'Currency',
        'discount_amount' => 'Discount',
        'total_paid' => 'Amount Paid',
        'total_due' => 'Amount Due',
        'total_refunded' => 'Total Refunded',
        'customer_is_guest' => 'Is Guest Order',
        'billing_country' => 'Billing Country',
        'billing_region' => 'Billing State or Province',
        'billing_postcode' => 'Billing Postcode',
        'billing_city' => 'Billing City',
        'shipping_country' => 'Shipping Country',
        'shipping_region' => 'Shipping State or Province',
        'shipping_postcode' => 'Shipping Postcode',
        'shipping_city' => 'Shipping City',
        'applied_rule_ids' => 'Applied Cart Price Rules',
    ];

    private const HELP = [
        'status' => 'What you see in the list of orders. Your shop can have its own.',
        'state' => 'The phase Magento puts an order in. Several statuses can belong to one phase.',
        'grand_total' => 'With shipping, tax and discount.',
        'subtotal' => 'The products, without shipping, tax and discount.',
        'discount_amount' => 'Magento stores a discount as a negative amount: -20 is 20 off.',
    ];

    /**
     * Attributes readable from a nested snapshot structure when the flat key
     * is absent: attribute => [payload key, nested key]. On a full miss the
     * hydrated order carries these as flat keys (OrderHydrator emits flat
     * payment_method and billing_/shipping_ address basics).
     */
    private const NESTED_SOURCES = [
        'payment_method' => ['payment', 'method'],
        'billing_country' => ['billing_address', 'country_id'],
        'billing_region' => ['billing_address', 'region'],
        'billing_postcode' => ['billing_address', 'postcode'],
        'billing_city' => ['billing_address', 'city'],
        'shipping_country' => ['shipping_address', 'country_id'],
        'shipping_region' => ['shipping_address', 'region'],
        'shipping_postcode' => ['shipping_address', 'postcode'],
        'shipping_city' => ['shipping_address', 'city'],
    ];

    /**
     * Aggregate-attribute metadata for the order root, resolved once from the
     * pool: code => ['label' => ..., 'input_type' => ...].
     *
     * @var array<string, array{label: string, input_type: string}>|null
     */
    private ?array $aggregateAttributes = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly SalesOptions $salesOptions,
        private readonly AggregateProviderPool $aggregateProviderPool,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(self::class);
    }

    /**
     * Aggregate attributes contributed to the order root via the pool, resolved
     * lazily and cached for the life of the condition instance.
     *
     * @return array<string, array{label: string, input_type: string}>
     */
    private function getAggregateAttributes(): array
    {
        return $this->aggregateAttributes ??=
            $this->aggregateProviderPool->getAttributeMetadata(HydrationProviderInterface::TYPE_ORDER);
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
        foreach ($this->getAggregateAttributes() as $code => $meta) {
            $attributes[$code] = __($meta['label']);
        }
        $this->setAttributeOption($attributes);
        return $this;
    }

    public function getFieldHelp(): string
    {
        $help = self::HELP[(string) $this->getAttribute()] ?? '';

        return $help === '' ? '' : (string) __($help);
    }

    /**
     * @return string
     */
    public function getInputType()
    {
        $code = (string)$this->getAttribute();
        $aggregates = $this->getAggregateAttributes();
        if (isset($aggregates[$code])) {
            return $aggregates[$code]['input_type'];
        }
        return match ($code) {
            'grand_total', 'subtotal', 'total_qty_ordered', 'weight',
            'discount_amount', 'total_paid', 'total_due', 'total_refunded' => 'numeric',
            'created_at' => 'date',
            'customer_is_guest' => 'boolean',
            'status', 'state', 'customer_group_id', 'store_id', 'payment_method', 'shipping_method',
            'order_currency_code', 'billing_country', 'shipping_country' => 'select',
            'applied_rule_ids' => 'multiselect',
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
            'multiselect' => 'multiselect',
            default => 'text',
        };
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getValueSelectOptions()
    {
        if (!$this->hasData('value_select_options')) {
            $code = (string)$this->getAttribute();
            $options = match ($code) {
                'status' => $this->hashToOptions($this->salesOptions->getStatuses()),
                'state' => $this->hashToOptions($this->salesOptions->getStates()),
                'customer_group_id' => $this->salesOptions->getCustomerGroups(),
                'store_id' => $this->salesOptions->getStores(),
                'payment_method' => $this->salesOptions->getPaymentMethods(),
                'shipping_method' => $this->salesOptions->getShippingMethods(),
                'applied_rule_ids' => $this->salesOptions->getCartPriceRules(),
                'order_currency_code' => $this->salesOptions->getCurrencies(),
                'billing_country', 'shipping_country' => $this->salesOptions->getCountries(),
                'billing_region', 'shipping_region' => $this->salesOptions->getRegions(),
                default => $this->getAggregateOptions($this->getAggregateAttributes()[$code] ?? []),
            };
            $this->setData('value_select_options', $options);
        }
        return $this->getData('value_select_options');
    }

    /**
     * @param DataObject $model
     */
    public function validate(DataObject $model): bool
    {
        $attribute = (string)$this->getAttribute();

        // applied_rule_ids is a flat comma-separated column matched as a SET:
        // explode it (snapshot-first, hydrate on miss) so the `is one of` /
        // `is not one of` operators reduce to a set intersection.
        if ($attribute === 'applied_rule_ids') {
            return $this->validateAppliedRuleIds($model);
        }

        if (!$model->hasData($attribute) && isset(self::NESTED_SOURCES[$attribute])) {
            [$payloadKey, $nestedKey] = self::NESTED_SOURCES[$attribute];
            $nested = $model->getData($payloadKey);
            if (is_array($nested) && array_key_exists($nestedKey, $nested)) {
                return $this->validateAttribute($nested[$nestedKey]);
            }
        }
        return parent::validate($model);
    }

    /**
     * Set-match the order's applied_rule_ids, snapshot-first then hydrated.
     * A present-but-empty list is the empty set (a real answer); a fully absent
     * attribute (neither snapshot nor hydrated order carries it) stays null so
     * only the negative operators match (fail-toward-false).
     */
    private function validateAppliedRuleIds(DataObject $model): bool
    {
        if ($model->hasData('applied_rule_ids')) {
            return (bool)$this->validateAttribute($this->splitRuleIds($model->getData('applied_rule_ids')));
        }
        $entity = $this->hydrateEntity($model);
        if ($entity !== null) {
            return (bool)$this->validateAttribute($this->splitRuleIds($entity->getData('applied_rule_ids')));
        }
        return (bool)$this->validateAttribute(null);
    }

    /**
     * Normalize a stored applied_rule_ids value ("1,4,7", or an already-split
     * array) into a list of non-empty id strings.
     *
     * @return string[]
     */
    private function splitRuleIds(mixed $raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } elseif (is_string($raw) || is_numeric($raw)) {
            $parts = preg_split('/\s*,\s*/', trim((string)$raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } else {
            $parts = [];
        }
        return array_values(array_filter(
            array_map(static fn ($v): string => trim((string)$v), $parts),
            static fn (string $v): bool => $v !== ''
        ));
    }

    /**
     * @param array<int|string, mixed> $hash
     * @return array<int, array{value: int|string, label: mixed}>
     */
    private function hashToOptions(array $hash): array
    {
        $options = [];
        foreach ($hash as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }
        return $options;
    }
}
