<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Relation\Resolver;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\RelationInterface;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * The open orders of a customer, newest first: when there are too many, the most
 * recent ones count.
 */
class CustomerOpenOrders implements RelationInterface
{
    /**
     * States that count as "open" for this relation.
     */
    private const OPEN_STATES = [Order::STATE_NEW, Order::STATE_PROCESSING, Order::STATE_HOLDED];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function getCode(): string
    {
        return 'customer.open_orders';
    }

    public function getLabel(): string
    {
        return (string) __("the customer's open orders");
    }

    public function getSourceEntityType(): string
    {
        return HydrationProviderInterface::TYPE_CUSTOMER;
    }

    public function getTargetEntityType(): string
    {
        return HydrationProviderInterface::TYPE_ORDER;
    }

    public function getCardinality(): string
    {
        return self::CARDINALITY_MANY;
    }

    public function resolveIds(DataObject $source, ?int $websiteId): array
    {
        $customerId = (int) ($source->getData('entity_id') ?: 0);
        $email = trim((string) $source->getData('email'));
        if ($customerId <= 0 && $email === '') {
            return [];
        }

        $connection = $this->resourceConnection->getConnection('sales');
        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('sales_order', 'sales'), 'entity_id')
                // A guest has no account, only the email address
                ->where(...($customerId > 0 ? ['customer_id = ?', $customerId] : ['customer_email = ?', $email]))
                ->where('state IN (?)', self::OPEN_STATES)
                ->order(['created_at DESC', 'entity_id DESC'])
        ));
    }
}
