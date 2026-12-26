<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Observer;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use MageOS\WorkflowsCatalog\Model\Product\CustomerPrice;
use MageOS\WorkflowsCatalog\Model\Product\SaleStarts;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes catalog.product.price_changed and catalog.product.status_changed.
 *
 * New products have no earlier price or status, so they don't count. The event
 * has the store the product was saved for: a price for one website is a change
 * in that store. A special price counts too when it is valid today, and then the
 * product goes on sale, see SaleStarts. SaleDetector finds those that begin later.
 *
 * catalog.product.created and .updated come from mageos-common-async-events. For
 * a new product it sends both of them.
 */
class ProductSaveObserver implements ObserverInterface
{
    public const EVENT_PRICE_CHANGED = 'catalog.product.price_changed';
    public const EVENT_STATUS_CHANGED = 'catalog.product.status_changed';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly CustomerPrice $customerPrice,
        private readonly SaleStarts $saleStarts
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $product = $observer->getEvent()->getData('product');
        if (!$product instanceof Product || !$product->getId()) {
            return;
        }

        $productId = (int) $product->getId();
        $storeId = (int) $product->getStoreId();
        $sku = (string) $product->getSku();

        if ($this->isNew($product)) {
            // Creation is upstream's catalog.product.created; nothing to do here.
            return;
        }

        $this->maybePublishPriceChanged($product, $productId, $sku, $storeId);
        $this->maybePublishStatusChanged($product, $productId, $sku, $storeId);
    }

    private function maybePublishPriceChanged(Product $product, int $productId, string $sku, int $storeId): void
    {
        $before = $after = ['type_id' => $product->getTypeId()];
        foreach (CustomerPrice::ATTRIBUTES as $attribute) {
            $before[$attribute] = $product->getOrigData($attribute);
            // Somebody may have loaded only a few attributes
            $after[$attribute] = $product->hasData($attribute) ? $product->getData($attribute) : $before[$attribute];
        }
        $change = $this->customerPrice->getChange($before, $after, $storeId);
        if ($change === null) {
            return;
        }
        $this->eventPublisher->publishSafely(self::EVENT_PRICE_CHANGED, static fn (): array => [
            'productId' => $productId,
            'entity_id' => $productId,
            'sku' => $sku,
            'store_id' => $storeId,
        ] + $change);
        if ($this->customerPrice->getSalePrice($before, $storeId) === null
            && $this->customerPrice->getSalePrice($after, $storeId) !== null
        ) {
            $this->eventPublisher->publishSafely(SaleStarts::EVENT, function () use ($productId, $storeId): ?array {
                $this->saleStarts->publish([$productId], $storeId);
                return null;
            });
        }
    }

    private function maybePublishStatusChanged(Product $product, int $productId, string $sku, int $storeId): void
    {
        $origStatus = $product->getOrigData('status');
        if ($origStatus === null) {
            return;
        }
        $from = (int) $origStatus;
        $to = (int) $product->getStatus();
        if ($from === $to) {
            return;
        }
        $this->eventPublisher->publishSafely(self::EVENT_STATUS_CHANGED, static fn (): array => [
            'productId' => $productId,
            'entity_id' => $productId,
            'sku' => $sku,
            'from_status' => self::getStatusLabel($from),
            'to_status' => self::getStatusLabel($to),
            'store_id' => $storeId,
        ]);
    }

    /**
     * New iff the model flags itself new or carries no original identity yet.
     */
    private function isNew(Product $product): bool
    {
        return $product->isObjectNew() || $product->getOrigData('entity_id') === null;
    }

    public static function getStatusLabel(int $status): string
    {
        return $status === Status::STATUS_ENABLED ? 'enabled' : 'disabled';
    }
}
