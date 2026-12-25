<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Relation\Resolver;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\RelationInterface;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * The other orders with the same email address, newest first: finds guests who buy
 * again. Canceled orders don't count, like in CustomerAggregateProvider.
 */
class OrderOrdersByEmail implements RelationInterface
{
    /**
     * Everything else was a purchase, also when it is closed by now
     */
    private const EXCLUDED_STATES = [Order::STATE_CANCELED];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function getCode(): string
    {
        return 'order.orders_by_email';
    }

    public function getLabel(): string
    {
        return (string) __('other orders with the same email');
    }

    public function getSourceEntityType(): string
    {
        return HydrationProviderInterface::TYPE_ORDER;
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
        $email = trim((string) $source->getData('customer_email'));
        if ($email === '') {
            return [];
        }

        // Only the IDs: shops that take orders by phone have thousands with the same email
        $connection = $this->resourceConnection->getConnection('sales');
        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->from($this->resourceConnection->getTableName('sales_order', 'sales'), 'entity_id')
                ->where('customer_email = ?', $email)
                ->where('state NOT IN (?)', self::EXCLUDED_STATES)
                ->where('entity_id <> ?', (int) $source->getData('entity_id'))
                ->order(['created_at DESC', 'entity_id DESC'])
        ));
    }
}
