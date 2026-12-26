<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Model\Rule\Hydrator;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;

/**
 * Conditions on the number of items on the wishlists of a customer. Without a
 * wishlist it's 0 and not empty, so "is 0" finds these customers.
 */
class CustomerWishlistAggregateProvider implements AggregateProviderInterface
{
    /**
     * Attribute code => [label, workflow input type]. Label is a raw string
     * ( __()-wrapped by the consuming condition root).
     */
    private const ATTRIBUTE_METADATA = [
        'wishlist_items_count' => ['label' => 'Number of Items on the Wish List', 'input_type' => 'numeric'],
    ];

    private const WISHLIST_TABLE = 'wishlist';
    private const WISHLIST_ITEM_TABLE = 'wishlist_item';

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        return self::ATTRIBUTE_METADATA;
    }

    /**
     * @return array{wishlist_items_count?: int}
     */
    public function getAggregates(int $customerId): array
    {
        if ($customerId <= 0) {
            // Not a real customer-root entity: nothing to compute.
            return [];
        }

        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(
                ['wi' => $this->resourceConnection->getTableName(self::WISHLIST_ITEM_TABLE)],
                ['items_count' => new Expression('COUNT(*)')]
            )
            ->join(
                ['w' => $this->resourceConnection->getTableName(self::WISHLIST_TABLE)],
                'w.wishlist_id = wi.wishlist_id',
                []
            )
            ->where('w.customer_id = ?', $customerId);

        // COUNT(*) over an empty join is a real 0 — the present, knowable value.
        return ['wishlist_items_count' => (int) $connection->fetchOne($select)];
    }
}
