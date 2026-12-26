<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Catalog\Model\Indexer\Product\Flat\Processor as FlatProcessor;
use Magento\Catalog\Model\Indexer\Product\Price\Processor as PriceProcessor;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Action as ProductAction;
use Magento\CatalogUrlRewrite\Observer\ProductProcessUrlRewriteSavingObserver;
use Magento\Catalog\Model\ResourceModel\Eav\Attribute;
use Magento\Catalog\Model\ResourceModel\Product\Website;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable;
use Magento\Framework\Event;
use Magento\Framework\Event\ManagerInterface as EventManagerInterface;
use Magento\Framework\Event\Observer;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\WorkflowsCatalog\Model\Attribute\ValueRemover;

/**
 * Changes a product without saving all of it, and does what a product save
 * would do afterwards: URL rewrites, price index, page cache. Product\Action
 * leaves these to its caller, and Magento only does them in the admin area.
 */
class ProductWriter
{
    public function __construct(
        private readonly ProductAction $productAction,
        private readonly ProductHelper $productHelper,
        private readonly PriceProcessor $priceProcessor,
        private readonly FlatProcessor $flatProcessor,
        private readonly ProductProcessUrlRewriteSavingObserver $urlRewriteObserver,
        private readonly EventManagerInterface $eventManager,
        private readonly EntityCacheCleaner $entityCacheCleaner,
        private readonly ValueRemover $valueRemover,
        private readonly Website $website,
        private readonly Configurable $configurable
    ) {
    }

    /**
     * @param Product[] $products
     * @param array<string, mixed> $values attribute code => stored value, null removes it
     * @throws \Exception
     */
    public function write(array $products, array $values, int $storeId): void
    {
        foreach ($products as $product) {
            $product->addData($values);
            if (isset($values['url_key']) && $product->dataHasChangedFor('url_key')) {
                // First, because it refuses an address that is taken. The old one redirects.
                $product->setData('save_rewrites_history', true);
                $this->urlRewriteObserver->execute(new Observer(['event' => new Event(['product' => $product])]));
            }
        }
        $this->productAction->updateAttributes($this->ids($products), $values, $storeId);
        $this->afterChange($products, $values);
    }

    /**
     * Remove the value of the chosen scope. A store view then shows the value
     * for all store views again.
     *
     * @return bool false when there was nothing to remove
     * @throws \Exception
     */
    public function clear(Product $product, Attribute $attribute, int $storeId): bool
    {
        if (!$this->valueRemover->remove($product, ProductInterface::class, $attribute, $storeId)) {
            return false;
        }
        // Without values this only updates "last change" and the search index
        $this->productAction->updateAttributes($this->ids([$product]), [], $storeId);
        $values = [(string)$attribute->getAttributeCode() => null];
        $product->addData($values);
        $this->afterChange([$product], $values);
        return true;
    }

    /**
     * @param Product $product
     * @param int[] $add
     * @param int[] $remove
     * @throws \Exception
     */
    public function changeWebsites(Product $product, array $add, array $remove): void
    {
        $productIds = $this->ids([$product]);
        if ($add !== []) {
            $this->productAction->updateWebsites($productIds, $add, 'add');
        }
        if ($remove !== []) {
            $this->productAction->updateWebsites($productIds, $remove, 'remove');
        }
        $this->priceProcessor->reindexList($productIds);
        $this->flatProcessor->reindexList($productIds);
        $this->refresh([$product]);
        $this->refreshProductPages($this->configurable->getParentIdsByChild($productIds));
    }

    /**
     * The parent may already be listed on every site and still have no sizes
     * to choose from. Check all the children in one read, without loading them.
     *
     * @param int[] $websiteIds
     * @return array<int, int[]> website ID => missing variant IDs
     */
    public function missingVariants(Product $product, array $websiteIds): array
    {
        if ($product->getTypeId() !== 'configurable') {
            return [];
        }
        $ids = $this->configurable->getChildrenIds((int) $product->getId())[0] ?? [];
        if (!$ids) {
            return [];
        }
        $current = $this->website->getWebsites(array_values($ids));
        $missing = [];
        foreach ($ids as $id) {
            foreach (array_diff($websiteIds, $current[$id] ?? []) as $websiteId) {
                $missing[$websiteId][] = (int) $id;
            }
        }
        return $missing;
    }

    /**
     * Only add missing links. Removing a parent must not unpublish a child
     * that another configurable product still sells.
     *
     * @param array<int, int[]> $missing website ID => missing variant IDs
     */
    public function addVariants(Product $product, array $missing): void
    {
        foreach ($missing as $websiteId => $ids) {
            foreach (array_chunk($ids, 200) as $chunk) {
                $this->productAction->updateWebsites($chunk, [$websiteId], 'add');
                $this->priceProcessor->reindexList($chunk);
                $this->flatProcessor->reindexList($chunk);
                $this->refreshProductPages($chunk);
            }
        }
        $this->refresh([$product]);
    }

    /**
     * @param array<int, int|string> $ids
     */
    private function refreshProductPages(array $ids): void
    {
        if ($ids) {
            $this->eventManager->dispatch('clean_cache_by_tags', ['object' => new ProductPages($ids)]);
        }
    }

    /**
     * Make the shop and later steps see what changed
     *
     * @param Product[] $products
     */
    public function refresh(array $products): void
    {
        foreach ($products as $product) {
            $this->eventManager->dispatch('clean_cache_by_tags', ['object' => $product]);
        }
        $this->entityCacheCleaner->clean();
    }

    /**
     * @param Product[] $products
     * @param array<string, mixed> $values
     */
    private function afterChange(array $products, array $values): void
    {
        $productIds = $this->ids($products);
        $changed = array_map(static fn (mixed $value): mixed => $value ?? '', $values);
        if ($this->productHelper->isDataForPriceIndexerWasChanged($changed)) {
            $this->priceProcessor->reindexList($productIds);
        }
        $this->flatProcessor->reindexList($productIds);
        $this->refresh($products);
    }

    /**
     * @param Product[] $products
     * @return int[]
     */
    private function ids(array $products): array
    {
        return array_map(static fn (Product $product): int => (int)$product->getId(), array_values($products));
    }
}
