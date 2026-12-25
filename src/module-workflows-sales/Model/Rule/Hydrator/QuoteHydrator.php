<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Rule\Hydrator;

use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use MageOS\Workflows\Model\Product\Pictures;
use MageOS\Workflows\Model\Rule\Hydrator\EntityDataConverter;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;
use MageOS\WorkflowsSales\Model\Cart\CartLink;

/**
 * quote hydrator: flat quote data enriched with `items` (full flat item
 * data — sku, name, qty, price, product_id, ...), a link to the cart and minimal flat address
 * basics (billing_country, billing_postcode, shipping_country,
 * shipping_postcode) — mirroring the trigger snapshot shape.
 */
class QuoteHydrator implements EntityHydratorInterface
{
    public function __construct(
        private readonly CartRepositoryInterface $cartRepository,
        private readonly EntityDataConverter $dataConverter,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly CartLink $cartLink,
        private readonly Pictures $pictures
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        try {
            $quote = $this->cartRepository->get($entityId);
        } catch (NoSuchEntityException | LocalizedException) {
            return null;
        }

        $data = $this->dataConverter->toFlatArray($quote, CartInterface::class);
        $items = [];
        // Magento leaves the items out once the cart was ordered
        foreach ($quote->getItems() ?: ($quote instanceof Quote ? $quote->getAllItems() : []) as $item) {
            $items[] = $this->dataConverter->toFlatArray($item, CartItemInterface::class);
        }
        $data['items'] = $this->pictures->addToItems(
            $items,
            (int) $quote->getStoreId(),
            $quote instanceof Quote ? array_map(
                static fn (Item $item): array => $item->toArray(['item_id', 'parent_item_id', 'product_id']),
                $quote->getAllItems()
            ) : null
        );
        $data['cart_url'] = $this->cartLink->getUrl((int) $quote->getStoreId(), $entityId);

        $billing = $quote->getBillingAddress();
        if ($billing !== null) {
            $data['billing_country'] = $billing->getCountryId();
            $data['billing_postcode'] = $billing->getPostcode();
        }
        if ($quote instanceof Quote) {
            $shipping = $quote->getShippingAddress();
            if ($shipping !== null) {
                $data['shipping_country'] = $shipping->getCountryId();
                $data['shipping_postcode'] = $shipping->getPostcode();
            }
        }

        return $this->dataObjectFactory->create(['data' => $data]);
    }
}
