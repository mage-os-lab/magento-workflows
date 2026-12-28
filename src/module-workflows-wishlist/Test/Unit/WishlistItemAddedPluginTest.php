<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Test\Unit;

use Magento\Framework\DataObject;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\WorkflowsWishlist\Model\WishlistLink;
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

        $result = (new WishlistItemAddedPlugin($publisher, $this->link()))
            ->afterAddNewItem(new FakeWishlist(7, 42), $item);

        $this->assertSame($item, $result);
        $this->assertSame([[
            'event' => 'wishlist.item_added',
            'data' => [
                'entity_id' => 55,
                'customer_id' => 42,
                'wishlist_id' => 7,
                'item_id' => 88,
                'wishlist_added_at' => '2026-03-03 14:30:00',
                'qty' => 2.0,
                'store_id' => 3,
                'wishlist_url' => 'https://shop.test/de/wishlist/',
            ],
        ]], $publisher->published);
    }

    public function testAnItemAddedTwiceInOneRequestIsOnlyPublishedOnce(): void
    {
        $publisher = new RecordingEventPublisher();
        $plugin = new WishlistItemAddedPlugin($publisher, $this->link());
        $wishlist = new FakeWishlist(7, 42);
        $item = new FakeWishlistItem(itemId: 88, productId: 55, wishlistId: 7, storeId: 3);
        $plugin->afterAddNewItem($wishlist, $item);
        $plugin->afterAddNewItem($wishlist, $item);
        $this->assertCount(1, $publisher->published);
    }

    public function testErrorsAndEditedItemsAreNotAdditions(): void
    {
        $publisher = new RecordingEventPublisher();
        $plugin = new WishlistItemAddedPlugin($publisher, $this->link());
        $wishlist = new FakeWishlist(7, 42);

        $this->assertSame('Choose a size.', $plugin->afterAddNewItem($wishlist, 'Choose a size.'));
        $plugin->afterAddNewItem(
            $wishlist,
            new FakeWishlistItem(itemId: 88, productId: 55),
            55,
            new DataObject(['action' => 'updateItem'])
        );
        // Magento found it on the list and only raised the quantity
        $plugin->afterAddNewItem($wishlist, new FakeWishlistItem(itemId: 88, productId: 55, wasOnTheList: true));

        $this->assertCount(0, $publisher->published);
    }

    private function link(): WishlistLink
    {
        return new WishlistLink(new class extends StubStoreManager {
            public function getStores($withDefault = false, $codeKey = false)
            {
                return [3 => new DataObject(['base_url' => 'https://shop.test/de/'])];
            }
        });
    }
}
