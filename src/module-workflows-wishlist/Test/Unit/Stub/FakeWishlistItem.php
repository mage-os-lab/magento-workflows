<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWishlist\Test\Unit\Stub;

use Magento\Wishlist\Model\Item;

/**
 * Wishlist Item stand-in for the wishlist_add_product observer: carries the
 * item id, product id, wishlist id, qty and store id. Skips the real Item
 * constructor (which pulls a large dependency graph) in both environments;
 * accessors are self-contained, exactly as the review pack's FakeReview does.
 *
 * @param mixed $itemId
 * @param mixed $productId
 * @param mixed $wishlistId
 * @param mixed $qty
 * @param mixed $storeId
 * @param mixed $wasOnTheList loaded from the database instead of new
 */
class FakeWishlistItem extends Item
{
    public function __construct(
        private $itemId = 0,
        private $productId = 0,
        private $wishlistId = 0,
        private $qty = 1,
        private $storeId = 0,
        private $wasOnTheList = false
    ) {
    }

    /**
     * @return mixed
     */
    public function getId()
    {
        return $this->itemId;
    }

    /**
     * @return string
     */
    public function getAddedAt()
    {
        return '2026-03-03 14:30:00';
    }

    /**
     * @return mixed
     */
    public function getProductId()
    {
        return $this->productId;
    }

    /**
     * @return mixed
     */
    public function getWishlistId()
    {
        return $this->wishlistId;
    }

    /**
     * @return mixed
     */
    public function getQty()
    {
        return $this->qty;
    }

    /**
     * @return mixed
     */
    public function getStoreId()
    {
        return $this->storeId;
    }

    /**
     * @param string|null $key
     * @return mixed
     */
    public function getOrigData($key = null)
    {
        return $this->wasOnTheList ? $this->itemId : null;
    }
}
