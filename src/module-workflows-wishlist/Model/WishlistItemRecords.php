<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Lookup\AbstractTriggerRecords;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Products on wish lists with their customer, for the test of a workflow
 */
class WishlistItemRecords extends AbstractTriggerRecords
{
    public function __construct(
        ResourceConnection $resourceConnection,
        TimezoneInterface $timezone,
        EntityLookupPool $lookupPool,
        private readonly WishlistLink $wishlistLink
    ) {
        parent::__construct($resourceConnection, $timezone, $lookupPool);
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()
            ->from(
                ['main' => $this->resourceConnection->getTableName('wishlist_item')],
                ['item_id' => 'wishlist_item_id', 'product_id', 'wishlist_id', 'added_at', 'qty', 'store_id']
            )
            ->join(
                ['list' => $this->resourceConnection->getTableName('wishlist')],
                'list.wishlist_id = main.wishlist_id',
                ['customer_id']
            )
            ->join(
                ['customer' => $this->resourceConnection->getTableName('customer_entity')],
                'customer.entity_id = list.customer_id',
                ['firstname', 'lastname']
            )
            ->order('main.wishlist_item_id DESC');
    }

    public function getRecordType(): string
    {
        return 'catalog_product';
    }

    protected function getRecordField(): string
    {
        return 'product_id';
    }

    protected function getSearchFields(): array
    {
        return ['customer.email', 'customer.lastname'];
    }

    protected function getHint(array $row): string
    {
        return (string) __('On the wish list of %1', trim($row['firstname'] . ' ' . $row['lastname']));
    }

    protected function getPayload(array $row): array
    {
        return [
            'customer_id' => (int) $row['customer_id'],
            'wishlist_id' => (int) $row['wishlist_id'],
            'item_id' => (int) $row['item_id'],
            'wishlist_added_at' => (string) $row['added_at'],
            'qty' => (float) $row['qty'],
            'store_id' => (int) $row['store_id'],
            'wishlist_url' => $this->wishlistLink->getUrl((int) $row['store_id']),
        ];
    }
}
