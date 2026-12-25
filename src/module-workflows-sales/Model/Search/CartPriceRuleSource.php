<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Search;

use Magento\Framework\EntityManager\MetadataPool;
use Magento\SalesRule\Api\Data\RuleInterface;
use Magento\SalesRule\Model\Rule;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class CartPriceRuleSource extends RecordSource
{
    public function __construct(
        private readonly SalesOptions $options,
        private readonly MetadataPool $metadataPool
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Cart Price Rules');
    }

    public function getDescription(): string
    {
        return (string) __('Finds cart price rules, for example those that end soon.');
    }

    public function getRecordType(): string
    {
        return 'cart_price_rule';
    }

    public function getTable(): string
    {
        return 'salesrule';
    }

    public function getIdColumn(): string
    {
        return 'rule_id';
    }

    public function getAclResource(): string
    {
        return 'Magento_SalesRule::quote';
    }

    public function getScopeFields(): array
    {
        return ['website' => 'website_ids'];
    }

    public function getFields(): array
    {
        // Adobe Commerce links the websites and groups to "row_id"
        $link = (string) $this->metadataPool->getMetadata(RuleInterface::class)->getLinkField();
        return [
            'name' => Field::text((string) __('Rule Name'), 'main.name'),
            'description' => Field::text((string) __('Description'), 'main.description'),
            'is_active' => Field::boolean((string) __('Active'), 'main.is_active'),
            'from_date' => Field::day((string) __('Start'), 'main.from_date'),
            'to_date' => Field::day((string) __('End'), 'main.to_date'),
            'coupon_type' => Field::select((string) __('Coupon'), 'main.coupon_type', static fn (): array => [
                Rule::COUPON_TYPE_NO_COUPON => __('No Coupon'),
                Rule::COUPON_TYPE_SPECIFIC => __('Specific Coupon'),
            ]),
            'coupon_code' => Field::text((string) __('Coupon Code'), 'coupon.code'),
            'times_used' => Field::number((string) __('Times Used'), 'main.times_used'),
            'uses_per_coupon' => Field::number((string) __('Uses per Coupon'), 'main.uses_per_coupon'),
            'uses_per_customer' => Field::number((string) __('Uses per Customer'), 'main.uses_per_customer'),
            'simple_action' => Field::select((string) __('Kind of Discount'), 'main.simple_action', self::getActions(...)),
            'discount_amount' => Field::number((string) __('Discount Amount'), 'main.discount_amount'),
            'sort_order' => Field::number((string) __('Priority'), 'main.sort_order'),
            'website_ids' => Field::related(
                (string) __('Website'),
                'main.' . $link,
                'salesrule_website',
                $link,
                'website_id',
                $this->options->getWebsites(...)
            ),
            'customer_group_ids' => Field::related(
                (string) __('Customer Group'),
                'main.' . $link,
                'salesrule_customer_group',
                $link,
                'customer_group_id',
                $this->options->getCustomerGroups(...)
            ),
        ];
    }

    public function getJoins(): array
    {
        return ['coupon' => ['salesrule_coupon', 'coupon.rule_id = main.rule_id AND coupon.is_primary = 1']];
    }

    /**
     * @return array<string, \Magento\Framework\Phrase>
     */
    public static function getActions(): array
    {
        return [
            Rule::BY_PERCENT_ACTION => __('Percent of product price discount'),
            Rule::BY_FIXED_ACTION => __('Fixed amount discount'),
            Rule::CART_FIXED_ACTION => __('Fixed amount discount for whole cart'),
            Rule::BUY_X_GET_Y_ACTION => __('Buy X get Y free (discount amount is Y)'),
        ];
    }
}
