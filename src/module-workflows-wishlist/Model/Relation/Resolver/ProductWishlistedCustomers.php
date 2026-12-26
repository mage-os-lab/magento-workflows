<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Model\Relation\Resolver;

use Magento\Catalog\Model\ResourceModel\Product\Relation;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use MageOS\Workflows\Api\RelationInterface;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;

/**
 * From a product to all customers who have it in a wishlist, for workflows like
 * "price drops: write to everybody who wants it".
 *
 * A wishlist holds the configurable product and, when the customer chose one, the
 * variant. Stock and prices change on the variant, so for a variant this also
 * finds everybody who saved its configurable product with this variant or without
 * choosing one.
 *
 * Wishlists don't belong to a website, so customers of all websites are found.
 * RelationContext limits their number.
 */
class ProductWishlistedCustomers implements RelationInterface
{
    private const WISHLIST_TABLE = 'wishlist';
    private const WISHLIST_ITEM_TABLE = 'wishlist_item';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly Relation $productRelation
    ) {
    }

    public function getCode(): string
    {
        return 'product.wishlisted_customers';
    }

    public function getLabel(): string
    {
        return (string) __('customers who have this product on the wish list');
    }

    public function getSourceEntityType(): string
    {
        return HydrationProviderInterface::TYPE_PRODUCT;
    }

    public function getTargetEntityType(): string
    {
        return HydrationProviderInterface::TYPE_CUSTOMER;
    }

    public function getCardinality(): string
    {
        return self::CARDINALITY_MANY;
    }

    public function resolveIds(DataObject $source, ?int $websiteId): array
    {
        $productId = (int) ($source->getData('entity_id') ?: $source->getData('product_id') ?: 0);
        if ($productId <= 0) {
            return [];
        }

        $parentIds = $this->productRelation->getRelationsByChildren([$productId])[$productId] ?? [];
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from(['wi' => $this->resourceConnection->getTableName(self::WISHLIST_ITEM_TABLE)], [])
            ->join(
                ['w' => $this->resourceConnection->getTableName(self::WISHLIST_TABLE)],
                'w.wishlist_id = wi.wishlist_id',
                ['customer_id']
            )
            ->where('w.customer_id > 0');
        if ($parentIds === []) {
            $select->where('wi.product_id = ?', $productId);
        } else {
            $select->join(
                ['p' => $this->resourceConnection->getTableName('catalog_product_entity')],
                'p.entity_id = wi.product_id',
                []
            )->joinLeft(
                ['o' => $this->resourceConnection->getTableName('wishlist_item_option')],
                "o.wishlist_item_id = wi.wishlist_item_id AND o.code = 'simple_product'",
                []
            )->where('wi.product_id IN (?)', [$productId, ...$parentIds])->where(
                "wi.product_id = ? OR (p.type_id = 'configurable' AND (o.value IS NULL OR o.value = ?))",
                $productId
            );
        }

        // RelationContext normalizes (intval + array_unique) and caps; a customer
        // with the same product in several wishlist items dedupes there.
        return array_map('intval', $connection->fetchCol($select));
    }
}
