<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use MageOS\WorkflowsCatalog\Observer\ProductSaveObserver;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use Psr\Log\LoggerInterface;

/**
 * The events of products that change without being saved: in the product list,
 * by the price API or by an import. Reads the values before and after in
 * portions, and nothing at all if no workflow needs them.
 */
class ProductChanges
{
    public const EVENT_CREATED = 'catalog.product.created';
    public const EVENT_UPDATED = 'catalog.product.updated';

    private const PORTION = 500;

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly CollectionFactory $collectionFactory,
        private readonly CustomerPrice $customerPrice,
        private readonly SaleStarts $saleStarts,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Publish what $change does to the products
     *
     * @param int[] $productIds
     * @param string[] $attributes that may change
     */
    public function watch(array $productIds, array $attributes, int $storeId, callable $change): mixed
    {
        $before = $this->read($productIds, $attributes, $storeId);
        $result = $change();
        $this->publish($before, $storeId);

        return $result;
    }

    /**
     * @param int[] $productIds
     * @param string[] $attributes
     * @return array<int, array<string, mixed>> product ID => SKU and the values that somebody needs
     */
    public function read(array $productIds, array $attributes, int $storeId): array
    {
        $values = [];
        try {
            $needed = $productIds === [] ? [] : $this->getNeededAttributes($attributes);
            foreach ($needed === [] ? [] : array_chunk(array_unique($productIds), self::PORTION) as $ids) {
                $products = $this->collectionFactory->create()
                    ->setStoreId($storeId)
                    ->addAttributeToSelect($needed)
                    ->addIdFilter($ids);
                foreach ($products as $product) {
                    $values[(int) $product->getId()] = [
                        'sku' => (string) $product->getSku(),
                        'type_id' => $product->getData('type_id'),
                    ];
                    foreach ($needed as $attribute) {
                        $values[(int) $product->getId()][$attribute] = $product->getData($attribute);
                    }
                }
            }
        } catch (\Exception $exception) {
            $this->logger->error(
                'Failed to read products for workflows: ' . $exception->getMessage(),
                ['exception' => $exception]
            );
            return [];
        }
        return $values;
    }

    /**
     * @param int[] $productIds
     */
    public function publishUpdated(array $productIds): void
    {
        $this->publishUpstream(self::EVENT_UPDATED, $productIds);
    }

    /**
     * @param int[] $productIds
     */
    public function publishCreated(array $productIds): void
    {
        $this->publishUpstream(self::EVENT_CREATED, $productIds);
    }

    /**
     * @param array<int, array<string, mixed>> $before from read()
     * @param int[] $updated products that count as updated, even with the same values
     */
    public function publish(array $before, int $storeId, array $updated = []): void
    {
        $attributes = array_diff(array_keys(reset($before) ?: []), ['sku', 'type_id']);
        $events = $sales = [];
        foreach ($this->read(array_keys($before), $attributes, $storeId) as $productId => $after) {
            $changed = array_filter(
                $attributes,
                fn (string $attribute): bool => $this->isDifferent($before[$productId][$attribute], $after[$attribute])
            );
            if ($changed !== []) {
                $updated[] = $productId;
            }
            $product = ['entity_id' => $productId, 'sku' => $after['sku'], 'store_id' => $storeId];
            if (in_array('status', $changed, true) && $before[$productId]['status'] !== null) {
                $events[ProductSaveObserver::EVENT_STATUS_CHANGED][] = $product + [
                    'from_status' => ProductSaveObserver::getStatusLabel((int) $before[$productId]['status']),
                    'to_status' => ProductSaveObserver::getStatusLabel((int) $after['status']),
                ];
            }
            $change = $changed === [] ? null
                : $this->customerPrice->getChange($before[$productId], $after, $storeId);
            if ($change !== null) {
                $events[ProductSaveObserver::EVENT_PRICE_CHANGED][] = $product + $change;
                if ($this->customerPrice->getSalePrice($before[$productId], $storeId) === null
                    && $this->customerPrice->getSalePrice($after, $storeId) !== null
                ) {
                    $sales[] = $productId;
                }
            }
        }
        $this->publishUpdated($updated);
        $this->send(fn () => $this->saleStarts->publish($sales, $storeId));
        foreach ($events as $event => $records) {
            $this->send(fn () => $this->eventPublisher->publishAll($event, $records));
        }
    }

    /**
     * @param string[] $attributes
     * @return string[]
     */
    private function getNeededAttributes(array $attributes): array
    {
        $needed = $this->eventPublisher->isUsed(self::EVENT_UPDATED) ? $attributes : [];
        if (in_array('status', $attributes, true)
            && $this->eventPublisher->isUsed(ProductSaveObserver::EVENT_STATUS_CHANGED)
        ) {
            $needed[] = 'status';
        }
        // What customers pay depends on all of them
        if (array_intersect(CustomerPrice::ATTRIBUTES, $attributes) !== []
            && ($this->eventPublisher->isUsed(ProductSaveObserver::EVENT_PRICE_CHANGED)
                || $this->eventPublisher->isUsed(SaleStarts::EVENT))
        ) {
            array_push($needed, ...CustomerPrice::ATTRIBUTES);
        }
        return array_values(array_unique($needed));
    }

    private function isDifferent(mixed $before, mixed $after): bool
    {
        if (is_numeric($before) && is_numeric($after)) {
            return (float) $before !== (float) $after;
        }
        return (is_array($before) ? $before : (string) $before) !== (is_array($after) ? $after : (string) $after);
    }

    /**
     * @param int[] $productIds
     */
    private function publishUpstream(string $event, array $productIds): void
    {
        $this->send(fn () => $this->eventPublisher->publishUpstream($event, array_map(
            static fn (int $productId): array => ['productId' => $productId],
            array_values(array_unique($productIds))
        )));
    }

    private function send(callable $publish): void
    {
        try {
            $publish();
        } catch (\Throwable $exception) {
            $this->logger->error(
                'Failed to publish product changes: ' . $exception->getMessage(),
                ['exception' => $exception]
            );
        }
    }
}
