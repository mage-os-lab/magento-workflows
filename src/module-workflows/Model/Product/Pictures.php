<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Product;

use Magento\Catalog\Helper\Image;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Image\ParamsBuilder;
use Magento\Catalog\Model\Product\Media\ConfigInterface as MediaConfig;
use Magento\Catalog\Model\View\Asset\ImageFactory;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\View\ConfigInterface as ViewConfig;
use Magento\Framework\View\Design\Theme\FlyweightFactory;
use Magento\Framework\View\DesignInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Search\EavFields;
use MageOS\Workflows\Model\Search\Field;

/**
 * The address of a product's picture, as the shop itself shows it in lists. That size is ready or is made when
 * somebody opens the address, and it is small enough for an email.
 */
class Pictures
{
    /** Of the theme, in the order of preference */
    private const SIZES = ['product_base_image', 'category_page_grid'];

    /** @var array<int, array<string, mixed>> by store view */
    private array $settings = [];

    public function __construct(
        private readonly EavFields $eavFields,
        private readonly StoreManagerInterface $storeManager,
        private readonly DesignInterface $design,
        private readonly FlyweightFactory $themeFactory,
        private readonly ViewConfig $viewConfig,
        private readonly ParamsBuilder $paramsBuilder,
        private readonly ImageFactory $imageFactory,
        private readonly MediaConfig $mediaConfig,
        private readonly State $appState
    ) {
    }

    /**
     * @param int[] $productIds
     * @param int $storeId 0 for the default store view
     * @return array<int, string> by product, only those that have a picture
     */
    public function getUrls(array $productIds, int $storeId = 0): array
    {
        $store = $this->storeManager->getStores()[$storeId] ?? $this->storeManager->getDefaultStoreView();
        if ($productIds === [] || $store === null) {
            return [];
        }
        $files = array_filter(array_column($this->eavFields->complete(
            Product::ENTITY,
            array_combine($productIds, array_map(static fn (int $id): array => ['id' => $id], $productIds)),
            ['image' => Field::text('', '')->addedLater()]
        ), 'image', 'id'));

        // Magento builds the address for the current store view
        $current = (int) $this->storeManager->getStore()->getId();
        $this->storeManager->setCurrentStore((int) $store->getId());
        try {
            return array_map(fn (string $file): string => $this->getUrl($file, (int) $store->getId()), $files);
        } finally {
            $this->storeManager->setCurrentStore($current);
        }
    }

    /**
     * Adds "image_url" to the products of a cart or an order. Of a product with variants, it's the picture of the
     * chosen variant.
     *
     * @param array<int, array<string, mixed>> $items
     * @param int $storeId
     * @param array<int, array<string, mixed>>|null $rows with the chosen variants, if $items doesn't have them
     * @return array<int, array<string, mixed>>
     */
    public function addToItems(array $items, int $storeId, ?array $rows = null): array
    {
        $rows ??= $items;
        $urls = $this->getUrls(
            array_values(array_unique(array_map(intval(...), array_column($rows, 'product_id')))),
            $storeId
        );
        $variants = [];
        foreach ($rows as $row) {
            if (isset($row['parent_item_id'], $row['product_id'])) {
                $variants[(int) $row['parent_item_id']] = (int) $row['product_id'];
            }
        }
        foreach ($items as $index => $item) {
            $variantId = ($item['product_type'] ?? '') === 'configurable' && isset($item['item_id'])
                ? $variants[(int) $item['item_id']] ?? 0
                : 0;
            $items[$index]['image_url'] = $urls[(int) $variantId] ?? $urls[(int) ($item['product_id'] ?? 0)] ?? null;
        }
        return $items;
    }

    private function getUrl(string $file, int $storeId): string
    {
        $settings = $this->settings[$storeId] ??= $this->getSettings($storeId);

        return $settings === []
            ? $this->mediaConfig->getMediaUrl($file)
            : $this->imageFactory->create(['miscParams' => $settings, 'filePath' => $file])->getUrl();
    }

    /**
     * @return array<string, mixed> nothing when the theme has none of the sizes
     */
    private function getSettings(int $storeId): array
    {
        $theme = $this->themeFactory->create(
            $this->design->getConfigurationDesignTheme(Area::AREA_FRONTEND, ['store' => $storeId])
        );
        // While an area is emulated, as in "workflow:run", a theme believes to be of that one and finds no files
        $sizes = $this->appState->emulateAreaCode(
            Area::AREA_FRONTEND,
            fn (): array => $this->viewConfig->getViewConfig(['area' => Area::AREA_FRONTEND, 'themeModel' => $theme])
                ->getMediaEntities('Magento_Catalog', Image::MEDIA_TYPE_CONFIG_NODE)
        );
        foreach (self::SIZES as $size) {
            if (isset($sizes[$size])) {
                return $this->paramsBuilder->build($sizes[$size], $storeId);
            }
        }
        return [];
    }
}
