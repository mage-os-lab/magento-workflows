<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Rule\Hydrator;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Visibility;
use Magento\CatalogUrlRewrite\Model\ProductUrlPathGenerator;
use Magento\Framework\DataObject;
use Magento\Framework\DataObjectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use MageOS\Workflows\Model\Product\Pictures;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\Hydrator\EntityDataConverter;
use MageOS\Workflows\Model\Rule\Hydrator\EntityHydratorInterface;

/**
 * Loads a product with its attributes, categories and websites, and with what other packages
 * add through AggregateProviderPool, such as its stock
 */
class ProductHydrator implements EntityHydratorInterface
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly EntityDataConverter $dataConverter,
        private readonly DataObjectFactory $dataObjectFactory,
        private readonly AggregateProviderPool $aggregateProviderPool,
        private readonly ProductUrlPathGenerator $urlPathGenerator,
        private readonly StoreManagerInterface $storeManager,
        private readonly Pictures $pictures
    ) {
    }

    public function hydrate(int $entityId): ?DataObject
    {
        try {
            $product = $this->productRepository->getById($entityId);
        } catch (NoSuchEntityException | LocalizedException) {
            return null;
        }

        if ($product instanceof Product) {
            // Force lazy link loads so `category_ids` and `website_ids` are
            // present in data (both back the multiselect special attributes).
            $product->getCategoryIds();
            $product->getWebsiteIds();
        }

        $data = array_merge(
            $this->dataConverter->toFlatArray($product, ProductInterface::class),
            $this->getAddress($product),
            ['image_url' => $this->pictures->getUrls([$entityId])[$entityId] ?? null],
            $this->aggregateProviderPool->getAggregates(HydrationProviderInterface::TYPE_PRODUCT, $entityId)
        );

        return $this->dataObjectFactory->create(['data' => $data]);
    }

    /**
     * The link customers know. Generated, because it's also needed for a
     * product that is just being deleted, when the shop has forgotten it.
     *
     * @return array{url_path?: string, product_url?: string}
     */
    private function getAddress(ProductInterface $product): array
    {
        $websiteIds = $product instanceof Product ? $product->getWebsiteIds() : [];
        if ($websiteIds === [] || (int) $product->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
            return [];
        }
        try {
            $store = $this->storeManager->getDefaultStoreView();
            if ($store === null || !in_array((int) $store->getWebsiteId(), array_map(intval(...), $websiteIds), true)) {
                $website = $this->storeManager->getWebsite((int) reset($websiteIds));
                $store = $website instanceof Website ? $website->getDefaultStore() : null;
            }
            // A website without a store view has no address
            if (!$store instanceof Store) {
                return [];
            }
            $path = $this->urlPathGenerator->getUrlPathWithSuffix($product, (int) $store->getId());
            return ['url_path' => $path, 'product_url' => $store->getBaseUrl() . $path];
        } catch (LocalizedException) {
            return [];
        }
    }
}
