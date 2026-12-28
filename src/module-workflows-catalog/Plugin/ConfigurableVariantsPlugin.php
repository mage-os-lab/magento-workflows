<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Plugin;

use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\ResourceModel\Product\Type\Configurable;
use Magento\Framework\App\ResourceConnection;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes every variant that saving a configurable product adds or removes.
 */
class ConfigurableVariantsPlugin
{
    public const EVENT_ADDED = 'catalog.product.variant_added';
    public const EVENT_REMOVED = 'catalog.product.variant_removed';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param Product $mainProduct
     * @param array<int|string, int|string> $productIds
     */
    public function aroundSaveProducts(
        Configurable $subject,
        callable $proceed,
        $mainProduct,
        array $productIds
    ): Configurable {
        if (!$this->eventPublisher->isUsed(self::EVENT_ADDED)
            && !$this->eventPublisher->isUsed(self::EVENT_REMOVED)
        ) {
            return $proceed($mainProduct, $productIds);
        }

        $before = $this->getVariantIds($subject, $mainProduct);
        $result = $proceed($mainProduct, $productIds);
        $after = $this->getVariantIds($subject, $mainProduct);

        $this->publish(self::EVENT_ADDED, $mainProduct, array_diff($after, $before));
        $this->publish(self::EVENT_REMOVED, $mainProduct, array_diff($before, $after));
        return $result;
    }

    /**
     * @return int[]
     */
    private function getVariantIds(Configurable $resource, Product $product): array
    {
        return array_map('intval', array_values($resource->getChildrenIds($product->getId())[0] ?? []));
    }

    /**
     * @param int[] $variantIds
     */
    private function publish(string $eventName, Product $product, array $variantIds): void
    {
        foreach ($variantIds as $variantId) {
            $this->eventPublisher->publishSafely($eventName, fn (): array => [
                'entity_id' => (int) $product->getId(),
                'variant_id' => $variantId,
                'variant_sku' => $this->getSku($variantId),
                'store_id' => 0,
            ]);
        }
    }

    private function getSku(int $productId): string
    {
        $connection = $this->resourceConnection->getConnection();
        return (string) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('catalog_product_entity'), ['sku'])
                ->where('entity_id = ?', $productId)
        );
    }
}
