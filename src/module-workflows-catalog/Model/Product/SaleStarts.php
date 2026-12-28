<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes catalog.product.sale_started, once per product and special price.
 *
 * Customers see a product and not its variants, so when variants go on sale, the event is about the product they
 * belong to. It comes once a day at most, however many variants are changed one after the other.
 */
class SaleStarts
{
    public const EVENT = 'catalog.product.sale_started';

    private const PORTION = 500;

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly CollectionFactory $collectionFactory,
        private readonly Configurable $configurable,
        private readonly CustomerPrice $customerPrice,
        private readonly CatalogHelper $catalogHelper
    ) {
    }

    /**
     * @param int[] $productIds products whose sale begins now
     * @param int $storeId
     */
    public function publish(array $productIds, int $storeId): void
    {
        if ($productIds === [] || !$this->eventPublisher->isUsed(self::EVENT)) {
            return;
        }
        $variantIds = [];
        foreach (array_chunk($productIds, self::PORTION) as $ids) {
            $events = [];
            foreach ($this->load($ids, $storeId) as $product) {
                if ((int) $product->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
                    $variantIds[] = (int) $product->getId();
                    continue;
                }
                $prices = $this->getPrices($product, $storeId);
                if ($prices !== null) {
                    $events[] = $this->describe(
                        $product,
                        $prices + ['sale_skus' => (string) $product->getSku()],
                        implode('|', $prices),
                        $storeId
                    );
                }
            }
            $this->eventPublisher->publishAll(self::EVENT, $events);
        }
        $parentIds = $variantIds === [] ? [] : $this->configurable->getParentIdsByChild($variantIds);
        foreach (array_chunk(array_unique(array_map(intval(...), $parentIds)), self::PORTION) as $ids) {
            $events = [];
            foreach ($this->load($ids, $storeId) as $product) {
                if ((int) $product->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
                    continue;
                }
                $prices = $this->getPricesOfVariants((int) $product->getId(), $storeId);
                // The sale of the variant can be over by now
                if ($prices['sale_skus'] !== '') {
                    $events[] = $this->describe($product, $prices, gmdate('Y-m-d'), $storeId);
                }
            }
            $this->eventPublisher->publishAll(self::EVENT, $events);
        }
    }

    /**
     * Only products that customers can buy
     *
     * @param int[] $productIds
     * @param int $storeId
     * @return iterable<Product>
     */
    private function load(array $productIds, int $storeId): iterable
    {
        return $productIds === [] ? [] : $this->collectionFactory->create()
            ->setStoreId($storeId)
            ->addAttributeToSelect([...CustomerPrice::ATTRIBUTES, 'visibility', 'tax_class_id'])
            ->addAttributeToFilter('status', ['eq' => Status::STATUS_ENABLED])
            ->addIdFilter($productIds);
    }

    /**
     * As the shop shows them, with or without tax
     *
     * @return array{regular_price: float, sale_price: float, sale_from: string, sale_until: string}|null
     */
    private function getPrices(Product $product, int $storeId): ?array
    {
        $salePrice = $this->customerPrice->getSalePrice($product->getData(), $storeId);
        $withTax = fn (float $price): float => (float) $this->catalogHelper
            ->getTaxPrice($product, $price, null, null, null, null, $storeId);

        return $salePrice === null ? null : [
            'regular_price' => $withTax((float) $product->getData('price')),
            'sale_price' => $withTax($salePrice),
            'sale_from' => substr((string) $product->getData('special_from_date'), 0, 10),
            'sale_until' => substr((string) $product->getData('special_to_date'), 0, 10),
        ];
    }

    /**
     * Which variants are on sale. No price unless all of them cost the same: one in an email has to be right for
     * the variant the customer picks.
     *
     * @return array<string, float|string>
     */
    private function getPricesOfVariants(int $productId, int $storeId): array
    {
        $skus = $sales = [];
        $variants = 0;
        foreach ($this->load($this->configurable->getChildrenIds($productId)[0] ?? [], $storeId) as $variant) {
            $variants++;
            $prices = $this->getPrices($variant, $storeId);
            if ($prices !== null) {
                $skus[] = (string) $variant->getSku();
                $sales[implode('|', $prices)] = $prices;
            }
        }
        return ['sale_skus' => implode(',', $skus)]
            + (count($sales) === 1 && count($skus) === $variants ? reset($sales) : []);
    }

    /**
     * @param Product $product
     * @param array<string, float|string> $prices
     * @param string $sale tells one sale of the product from the next
     * @param int $storeId
     * @return array<string, mixed>
     */
    private function describe(Product $product, array $prices, string $sale, int $storeId): array
    {
        return array_filter([
            'entity_id' => (int) $product->getId(),
            'sku' => (string) $product->getSku(),
            'store_id' => $storeId,
            // The dispatcher starts a workflow only once for the same ID
            'event_id' => sprintf('sale:%d:%d:%s', $product->getId(), $storeId, $sale),
        ] + $prices, static fn (mixed $value): bool => $value !== '');
    }
}
