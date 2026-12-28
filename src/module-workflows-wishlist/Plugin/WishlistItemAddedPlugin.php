<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Plugin;

use Magento\Framework\DataObject;
use Magento\Wishlist\Model\Item;
use Magento\Wishlist\Model\Wishlist;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use MageOS\WorkflowsWishlist\Model\WishlistLink;

/**
 * Publishes wishlist.item_added for every way into a wishlist: product page,
 * cart ("Move to Wishlist"), REST and GraphQL. The core event of the wishlist
 * controller only covers the first one.
 */
class WishlistItemAddedPlugin
{
    public const EVENT_NAME = 'wishlist.item_added';

    /** @var \WeakMap<Item, true> Items added through this wishlist object have no original data yet. */
    private readonly \WeakMap $added;

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly WishlistLink $wishlistLink
    ) {
        $this->added = new \WeakMap();
    }

    /**
     * @param Item|string $result a string is an error message
     * @param int|\Magento\Catalog\Model\Product $product
     * @param DataObject|array<int|string, mixed>|string|null $buyRequest
     * @return Item|string
     */
    public function afterAddNewItem(Wishlist $subject, $result, $product = null, $buyRequest = null)
    {
        $isEdit = $buyRequest instanceof DataObject && $buyRequest->getData('action') === 'updateItem';
        if ($isEdit || !$result instanceof Item || (int) $result->getProductId() <= 0) {
            return $result;
        }
        // A product that is already on the list was loaded from it. Only its quantity goes up.
        if ($result->getOrigData('wishlist_item_id') !== null || isset($this->added[$result])) {
            return $result;
        }
        $this->added[$result] = true;

        $this->eventPublisher->publishSafely(self::EVENT_NAME, fn (): array => [
            'entity_id' => (int) $result->getProductId(),
            'customer_id' => (int) $subject->getCustomerId(),
            'wishlist_id' => (int) $subject->getId(),
            'item_id' => (int) $result->getId(),
            'wishlist_added_at' => (string) $result->getAddedAt(),
            'qty' => (float) $result->getQty(),
            'store_id' => (int) $result->getStoreId(),
            'wishlist_url' => $this->wishlistLink->getUrl((int) $result->getStoreId()),
        ]);

        return $result;
    }
}
