<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Test\Unit;

use Magento\Framework\DataObject;
use MageOS\WorkflowsWishlist\Plugin\WishlistItemAddedPlugin;
use MageOS\WorkflowsWishlist\Test\Unit\Stub\FakeWishlist;
use MageOS\WorkflowsWishlist\Test\Unit\Stub\FakeWishlistItem;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class WishlistItemAddedPluginTest extends TestCase
{
    public function testPublishesTheProductWithItsCustomer(): void
    {
        $publisher = new RecordingEventPublisher();
        $item = new FakeWishlistItem(itemId: 88, productId: 55, wishlistId: 7, qty: 2.0, storeId: 3);

        $result = (new WishlistItemAddedPlugin($publisher))
            ->afterAddNewItem(new FakeWishlist(7, 42), $item);

        $this->assertSame($item, $result);
        $this->assertSame([[
            'event' => 'wishlist.item_added',
            'data' => [
                'entity_id' => 55,
                'customer_id' => 42,
                'wishlist_id' => 7,
                'item_id' => 88,
                'qty' => 2.0,
                'store_id' => 3,
            ],
        ]], $publisher->published);
    }

    public function testErrorsAndEditedItemsAreNotAdditions(): void
    {
        $publisher = new RecordingEventPublisher();
        $plugin = new WishlistItemAddedPlugin($publisher);
        $wishlist = new FakeWishlist(7, 42);

        $this->assertSame('Choose a size.', $plugin->afterAddNewItem($wishlist, 'Choose a size.'));
        $plugin->afterAddNewItem(
            $wishlist,
            new FakeWishlistItem(itemId: 88, productId: 55),
            55,
            new DataObject(['action' => 'updateItem'])
        );

        $this->assertCount(0, $publisher->published);
    }
}
