<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Model\Product\Type;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * What customers pay today: the special price while it is valid, or else the price. Without the price rules of
 * the catalog and the prices for groups, which don't belong to the product alone.
 */
class CustomerPrice
{
    /** What it depends on, besides the type of the product */
    public const ATTRIBUTES = ['price', 'special_price', 'special_from_date', 'special_to_date'];

    public function __construct(
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @param array<string, mixed> $values the attributes above and type_id
     * @param int $storeId
     * @return float|null null when there is no sale today
     */
    public function getSalePrice(array $values, int $storeId): ?float
    {
        if (!is_numeric($values['price'] ?? null) || !is_numeric($values['special_price'] ?? null)) {
            return null;
        }
        $price = (float) $values['price'];
        $salePrice = (float) $values['special_price'];
        if (($values['type_id'] ?? '') === Type::TYPE_BUNDLE) {
            // There it's a percentage
            $salePrice = round($price * $salePrice / 100, 4);
        }
        return $salePrice < $price && $this->timezone->isScopeDateInInterval(
            $storeId,
            $values['special_from_date'] ?? null,
            $values['special_to_date'] ?? null
        ) ? $salePrice : null;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @param int $storeId
     * @return array<string, float>|null for the event "Product Price Changed", null when nothing has changed
     */
    public function getChange(array $before, array $after, int $storeId): ?array
    {
        // A new product or one with variants has no price to compare with
        if (!is_numeric($before['price'] ?? null)) {
            return null;
        }
        $change = [
            'from_price' => $this->getSalePrice($before, $storeId) ?? (float) $before['price'],
            'to_price' => $this->getSalePrice($after, $storeId) ?? (float) ($after['price'] ?? 0),
            'from_regular_price' => (float) $before['price'],
            'to_regular_price' => (float) ($after['price'] ?? 0),
        ];
        return $change['from_price'] === $change['to_price']
            && $change['from_regular_price'] === $change['to_regular_price'] ? null : $change;
    }
}
