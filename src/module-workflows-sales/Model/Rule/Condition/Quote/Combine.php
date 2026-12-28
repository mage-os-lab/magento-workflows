<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Condition\Quote;

use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\Condition\AbstractWorkflowCombine;
use MageOS\Workflows\Model\Rule\ConditionCombinePool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * The conditions of workflows that run for carts: fields of the cart, its items and its
 * customer. A guest's cart has no customer, so conditions on one don't match.
 */
class Combine extends AbstractWorkflowCombine
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly Attribute $conditionAttribute,
        private readonly RelationPool $relationPool,
        private readonly ConditionCombinePool $combinePool,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(self::class);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getNewChildSelectOptions()
    {
        $attributeOptions = [];
        foreach ($this->conditionAttribute->loadAttributeOptions()->getAttributeOption() as $code => $label) {
            $attributeOptions[] = ['value' => Attribute::class . '|' . $code, 'label' => $label];
        }
        // The Customer subtree is the customer pack's root combine, resolved
        // by entity type through the engine pool so this pack never
        // compile-references the customer pack; without it the subtree is
        // simply not offered.
        $customerOptions = [];
        $customerCombineClass = $this->combinePool->getCombineClass(HydrationProviderInterface::TYPE_CUSTOMER);
        if ($customerCombineClass !== null) {
            $customerOptions[] = ['value' => $customerCombineClass, 'label' => __('Customer')];
        }
        return array_merge_recursive(
            parent::getNewChildSelectOptions(),
            [
                ['value' => self::class, 'label' => __('Group of conditions')],
                ['value' => ItemsFound::class, 'label' => __('Products in the cart')],
                ...$customerOptions,
                ['label' => __('Cart'), 'value' => $attributeOptions],
            ],
            $this->relatedEntityChildOptions($this->relationPool, HydrationProviderInterface::TYPE_QUOTE)
        );
    }
}
