<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Plugin;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\NameList;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

/**
 * "Get Customers" can look for those who have a product on the wish list, "Get Products" for the
 * products on the wish list of a customer.
 *
 * As in ProductWishlistedCustomers, the SKU of a variant also finds everybody who saved its product without
 * choosing one. Somebody who chose another variant doesn't want this one.
 */
class AddWishlistToSearch
{
    public const FIELD = 'wishlist_skus';
    public const LATEST_ITEM = 'wishlist_latest_item';
    public const CUSTOMERS = 'wishlist_customers';

    public function __construct(
        private readonly Product $productResource,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param RecordSource $subject
     * @param array<string, Field> $fields
     * @return array<string, Field>
     */
    public function afterGetFields(RecordSource $subject, array $fields): array
    {
        if ($subject->getRecordType() === HydrationProviderInterface::TYPE_CUSTOMER) {
            $fields[self::FIELD] = Field::names(
                (string) __('Products on the Wish List (SKU)'),
                fn (string $operator, array $skus, \Closure $quote, \Closure $table): string => match ($operator) {
                    NameList::ALL => implode(' AND ', array_map(
                        fn (string $sku): string => $this->getCondition([$sku], $quote, $table),
                        $skus
                    )),
                    NameList::NONE => 'NOT ' . $this->getCondition($skus, $quote, $table),
                    default => $this->getCondition($skus, $quote, $table),
                }
            );
            // For one email about several products: only the run of the latest one sends it
            $fields[self::LATEST_ITEM] = Field::number(
                (string) __('Latest Wish List Entry (ID)'),
                sprintf(
                    '(SELECT MAX(wish.wishlist_item_id) FROM %s AS wishes JOIN %s AS wish'
                    . ' ON wish.wishlist_id = wishes.wishlist_id WHERE wishes.customer_id = main.entity_id)',
                    $this->resourceConnection->getTableName('wishlist'),
                    $this->resourceConnection->getTableName('wishlist_item')
                )
            )->onlySearch();
        }
        if ($subject->getRecordType() === HydrationProviderInterface::TYPE_PRODUCT) {
            $fields[self::CUSTOMERS] = Field::names(
                (string) __('On the Wish List of (Customer ID)'),
                fn (string $operator, array $ids, \Closure $quote, \Closure $table): string => match ($operator) {
                    NameList::ALL => implode(' AND ', array_map(
                        fn (string $id): string => $this->isWishOf([$id], $quote, $table),
                        $ids
                    )),
                    NameList::NONE => 'NOT ' . $this->isWishOf($ids, $quote, $table),
                    default => $this->isWishOf($ids, $quote, $table),
                }
            );
        }
        return $fields;
    }

    /**
     * Both parts start with the product, so they don't read all wish lists
     *
     * @param string[] $skus
     * @param \Closure(string): string $quote
     * @param \Closure(string): string $table adds the table prefix
     */
    private function getCondition(array $skus, \Closure $quote, \Closure $table): string
    {
        $skus = implode(', ', array_map($quote, $skus));
        $customers = sprintf(
            'SELECT wishes.customer_id FROM %s AS wishes JOIN %s AS wish ON wish.wishlist_id = wishes.wishlist_id',
            $table('wishlist'),
            $table('wishlist_item')
        );
        $product = $table('catalog_product_entity');
        $isWish = "main.entity_id IN ($customers JOIN $product AS product ON product.entity_id = wish.product_id"
            . " WHERE product.sku IN ($skus))";
        $isVariantOfWish = "main.entity_id IN ($customers"
            . " JOIN $product AS parent ON parent.entity_id = wish.product_id"
            . ' JOIN ' . $table('catalog_product_super_link') . ' AS link ON link.parent_id = parent.'
            . $this->productResource->getLinkField()
            . " JOIN $product AS variant ON variant.entity_id = link.product_id"
            . ' LEFT JOIN ' . $table('wishlist_item_option') . ' AS choice'
            . " ON choice.wishlist_item_id = wish.wishlist_item_id AND choice.code = 'simple_product'"
            . " WHERE variant.sku IN ($skus) AND (choice.value IS NULL OR choice.value = variant.entity_id))";

        return "($isWish OR $isVariantOfWish)";
    }

    /**
     * @param string[] $customerIds
     * @param \Closure(string): string $quote
     * @param \Closure(string): string $table adds the table prefix
     */
    private function isWishOf(array $customerIds, \Closure $quote, \Closure $table): string
    {
        return sprintf(
            '(main.entity_id IN (SELECT wish.product_id FROM %s AS wishes JOIN %s AS wish'
            . ' ON wish.wishlist_id = wishes.wishlist_id WHERE wishes.customer_id IN (%s)))',
            $table('wishlist'),
            $table('wishlist_item'),
            implode(', ', array_map($quote, $customerIds))
        );
    }
}
