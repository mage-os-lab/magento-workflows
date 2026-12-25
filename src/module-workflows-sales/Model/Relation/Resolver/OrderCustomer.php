<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Relation\Resolver;

use Magento\Framework\DataObject;
use MageOS\Workflows\Api\RelationInterface;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * The customer of an order. Orders of guests have none.
 */
class OrderCustomer implements RelationInterface
{
    public function getCode(): string
    {
        return 'order.customer';
    }

    public function getLabel(): string
    {
        return (string) __("the order's registered customer");
    }

    public function getSourceEntityType(): string
    {
        return HydrationProviderInterface::TYPE_ORDER;
    }

    public function getTargetEntityType(): string
    {
        return HydrationProviderInterface::TYPE_CUSTOMER;
    }

    public function getCardinality(): string
    {
        return self::CARDINALITY_ONE;
    }

    public function resolveIds(DataObject $source, ?int $websiteId): array
    {
        $customerId = (int) ($source->getData('customer_id') ?: 0);
        return $customerId > 0 ? [$customerId] : [];
    }
}
