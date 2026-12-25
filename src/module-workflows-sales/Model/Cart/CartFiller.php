<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Cart;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Model\Quote;

/**
 * Puts the products of one cart into another, the way a visitor would: with today's prices, stock and rules
 * of the shop. Nothing else of the first cart is read, and it stays as it is.
 */
class CartFiller
{
    /**
     * What a visitor chooses on the product page. Other extensions keep more there, such as the name and email
     * address of the person who gets a gift card, and that is nobody else's business.
     */
    private const CHOICES = ['options', 'super_attribute', 'bundle_option', 'bundle_option_qty', 'links'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ProductRepositoryInterface $productRepository
    ) {
    }

    /**
     * Products the cart already has stay as they are, so opening a link twice changes nothing.
     *
     * @param Quote $cart
     * @param int $sourceId ID of the other cart
     * @return array{added: int, problems: string[]} what couldn't be added, as sentences for the visitor
     */
    public function fill(Quote $cart, int $sourceId): array
    {
        $present = [];
        foreach ($cart->getAllVisibleItems() as $item) {
            $present[$this->getKey((int) $item->getProductId(), $item->getBuyRequest()->getData())] = true;
        }

        $added = 0;
        $problems = [];
        foreach ($this->getItems($sourceId) as $item) {
            $request = (array) json_decode((string) $item['request'], true);
            if (isset($present[$this->getKey((int) $item['product_id'], $request)])) {
                continue;
            }
            $qty = $this->add($cart, (int) $item['product_id'], $this->getChoices($request), (float) $item['qty']);
            $added += $qty > 0 ? 1 : 0;
            if ($qty === null) {
                $problems[] = (string) __('"%1" isn\'t available any more.', $item['name']);
            } elseif ($qty <= 0) {
                $problems[] = (string) __(
                    '"%1" couldn\'t be added the way it was. Please choose it again in the shop.',
                    $item['name']
                );
            } elseif ($qty < (float) $item['qty']) {
                $problems[] = (string) __(
                    '"%1" can\'t be ordered %2 times right now, so 1 is in your cart.',
                    $item['name'],
                    (float) $item['qty']
                );
            }
        }

        return ['added' => $added, 'problems' => $problems];
    }

    /**
     * Straight from the table: loading the cart would also load whose it is, and leave out products that
     * were disabled without a word.
     *
     * @param int $quoteId
     * @return array<int, array<string, string|null>>
     */
    private function getItems(int $quoteId): array
    {
        $connection = $this->resourceConnection->getConnection('checkout');

        return $connection->fetchAll(
            $connection->select()
                ->from(
                    ['item' => $this->resourceConnection->getTableName('quote_item', 'checkout')],
                    ['product_id', 'name', 'qty']
                )
                ->joinLeft(
                    ['choice' => $this->resourceConnection->getTableName('quote_item_option', 'checkout')],
                    "choice.item_id = item.item_id AND choice.code = 'info_buyRequest'",
                    ['request' => 'value']
                )
                ->where('item.quote_id = ?', $quoteId)
                ->where('item.parent_item_id IS NULL')
                ->order('item.item_id')
        );
    }

    /**
     * @param Quote $cart
     * @param int $productId
     * @param array<string, mixed> $choices
     * @param float $qty
     * @return float|null how many were added, null when the shop doesn't sell it any more
     */
    private function add(Quote $cart, int $productId, array $choices, float $qty): ?float
    {
        // If there aren't enough left, one is better than none
        foreach ($qty > 1 ? [$qty, 1.0] : [$qty] as $number) {
            try {
                $product = $this->productRepository->getById($productId, false, (int) $cart->getStoreId(), true);
                if (!$product instanceof Product || !$this->isSoldHere($product, $cart)) {
                    return null;
                }
                $request = new DataObject($choices + ['product' => $productId, 'qty' => $number]);
                // Magento returns a text when something has to be chosen again
                if (!is_string($cart->addProduct($product, $request))) {
                    return $number;
                }
            } catch (NoSuchEntityException) {
                return null;
            } catch (LocalizedException) {
                continue;
            }
        }
        return 0.0;
    }

    private function isSoldHere(Product $product, Quote $cart): bool
    {
        return $product->isSalable()
            && in_array((int) $cart->getStore()->getWebsiteId(), array_map('intval', $product->getWebsiteIds()), true);
    }

    /**
     * @param int $productId
     * @param array<string, mixed> $request
     * @return string the same for the same product with the same choices
     */
    private function getKey(int $productId, array $request): string
    {
        $choices = $this->getChoices($request);
        array_walk_recursive($choices, static function (mixed &$value): void {
            $value = (string) $value;
        });

        return $productId . json_encode($choices);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function getChoices(array $request): array
    {
        $choices = array_filter(array_intersect_key($request, array_flip(self::CHOICES)));
        if (is_array($choices['options'] ?? null)) {
            // Files that somebody has uploaded stay with them
            $choices['options'] = array_filter(
                $choices['options'],
                static fn (mixed $value): bool => !is_array($value) || !isset($value['secret_key'])
            );
        }
        ksort($choices);

        return array_filter($choices);
    }
}
