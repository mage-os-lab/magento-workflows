<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit;

use Magento\Catalog\Api\BasePriceStorageInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\DataObject;
use MageOS\WorkflowsCatalog\Model\Product\ProductChanges;
use MageOS\WorkflowsCatalog\Plugin\PriceApiPlugin;
use MageOS\WorkflowsCatalog\Plugin\ProductMassUpdatePlugin;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\RecordingEventPublisher;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\RecordingLogger;
use MageOS\WorkflowsCatalog\Test\Unit\Stub\SaleFixture;
use PHPUnit\Framework\TestCase;

/**
 * Products that change without being saved: in the product list and by the price API
 */
class ProductMassUpdatePluginTest extends TestCase
{
    /** @var array<int, array<string, mixed>> product ID => data */
    public array $products = [];

    /** @var array<int, int> number of products read at once */
    public array $reads = [];

    private RecordingEventPublisher $publisher;

    private object $sales;

    public function setUp(): void
    {
        $this->products = [
            1 => ['id' => 1, 'sku' => 'A', 'status' => '1', 'price' => '10.000000', 'color' => null],
            2 => ['id' => 2, 'sku' => 'B', 'status' => '2', 'price' => '12.500000', 'color' => '4'],
            // A configurable product has no price of its own
            3 => ['id' => 3, 'sku' => 'C', 'status' => '2', 'price' => null, 'color' => ''],
        ];
        $this->reads = [];
        $this->publisher = new RecordingEventPublisher();
        $this->sales = SaleFixture::saleStarts();
    }

    private function changes(): ProductChanges
    {
        $factory = new class ($this) extends CollectionFactory {
            public function __construct(private readonly ProductMassUpdatePluginTest $test)
            {
            }

            public function create(array $data = [])
            {
                return new class ($this->test) implements \IteratorAggregate {
                    private array $ids = [];

                    public function __construct(private readonly ProductMassUpdatePluginTest $test)
                    {
                    }

                    public function setStoreId(int $storeId): self
                    {
                        return $this;
                    }

                    public function addAttributeToSelect(array $attributes): self
                    {
                        return $this;
                    }

                    public function addIdFilter(array $ids): self
                    {
                        $this->ids = $ids;
                        return $this;
                    }

                    public function getIterator(): \Iterator
                    {
                        $this->test->reads[] = count($this->ids);
                        foreach (array_intersect_key($this->test->products, array_flip($this->ids)) as $data) {
                            yield new DataObject($data);
                        }
                    }
                };
            }
        };
        return new ProductChanges(
            $this->publisher,
            $factory,
            SaleFixture::customerPrice(),
            $this->sales,
            new RecordingLogger()
        );
    }

    private function update(array $attributes): void
    {
        $action = (new \ReflectionClass(Action::class))->newInstanceWithoutConstructor();
        $result = (new ProductMassUpdatePlugin($this->changes()))->aroundUpdateAttributes(
            $action,
            function (array $ids, array $attributes) use ($action): Action {
                foreach ($ids as $id) {
                    $this->products[$id] = $attributes + $this->products[$id];
                }
                return $action;
            },
            array_map('strval', array_keys($this->products)),
            $attributes,
            0
        );
        $this->assertSame($action, $result);
    }

    /**
     * @return int[]
     */
    private function updated(): array
    {
        return array_column(array_column($this->publisher->only('catalog.product.updated'), 'data'), 'productId');
    }

    public function testPublishesEveryProductWhoseStatusChanges(): void
    {
        $this->update(['status' => 2]);

        $this->assertSame([
            ['event' => 'catalog.product.updated', 'data' => ['productId' => 1]],
            [
                'event' => 'catalog.product.status_changed',
                'data' => [
                    'entity_id' => 1,
                    'sku' => 'A',
                    'store_id' => 0,
                    'from_status' => 'enabled',
                    'to_status' => 'disabled',
                ],
            ],
        ], $this->publisher->published);
    }

    public function testPublishesPriceChangesAndOneUpdatePerProduct(): void
    {
        $this->update(['price' => '12.5', 'color' => 4]);

        $prices = $this->publisher->only('catalog.product.price_changed');
        $this->assertCount(1, $prices);
        $this->assertSame(10.0, $prices[0]['data']['from_price']);
        $this->assertSame(12.5, $prices[0]['data']['to_price']);
        $this->assertSame([1, 3], $this->updated());
    }

    public function testASpecialPriceIsAChangeToo(): void
    {
        $this->publisher->used = ['catalog.product.price_changed'];
        $this->update(['special_price' => '8', 'special_from_date' => '2026-12-24 00:00:00']);

        $prices = array_column($this->publisher->only('catalog.product.price_changed'), 'data');
        $this->assertSame([[1, 10.0, 8.0], [2, 12.5, 8.0]], array_map(
            static fn (array $data): array => [$data['entity_id'], $data['from_price'], $data['to_price']],
            $prices
        ));
        $this->assertSame([1, 2], $this->sales->started);

        $this->update(['special_price' => '7']);
        $this->assertCount(4, $this->publisher->only('catalog.product.price_changed'));
        $this->assertSame([1, 2], $this->sales->started, 'They are on sale already');
    }

    public function testNothingIsReadIfNoWorkflowNeedsIt(): void
    {
        $this->publisher->used = [];
        $this->update(['price' => '1', 'color' => 4]);
        $this->publisher->used = ['catalog.product.price_changed'];
        $this->update(['color' => 5]);

        $this->assertSame([[], []], [$this->reads, $this->publisher->published]);

        $this->update(['price' => '2', 'color' => 6]);
        $this->assertSame([3, 3], $this->reads);
        $this->assertSame(['catalog.product.price_changed'], array_unique($this->publisher->eventNames()));
    }

    public function testManyProductsAreReadInPortions(): void
    {
        for ($id = 1; $id <= 1200; $id++) {
            $this->products[$id] = ['id' => $id, 'sku' => 'S' . $id, 'color' => '1'];
        }
        $this->update(['color' => 2]);

        $this->assertSame([500, 500, 200, 500, 500, 200], $this->reads);
        $this->assertSame(range(1, 1200), $this->updated());
    }

    public function testAProductInAnotherWebsiteIsUpdated(): void
    {
        (new ProductMassUpdatePlugin($this->changes()))->afterUpdateWebsites(
            (new \ReflectionClass(Action::class))->newInstanceWithoutConstructor(),
            null,
            ['1', '3', '3']
        );
        $this->assertSame([1, 3], $this->updated());
    }

    public function testPricesOfThePriceApi(): void
    {
        $resource = new class extends ProductResource {
            public function __construct()
            {
            }

            public function getProductsIdsBySkus(array $productSkuList)
            {
                return array_intersect_key(['A' => '1', 'B' => '2'], array_flip($productSkuList));
            }
        };
        $price = static fn (string $sku): object => new class ($sku) {
            public function __construct(private readonly string $sku)
            {
            }

            public function getSku(): string
            {
                return $this->sku;
            }

            public function getStoreId(): int
            {
                return 0;
            }
        };
        $storage = new class implements BasePriceStorageInterface {
            public function get(array $skus)
            {
                return [];
            }

            public function update(array $prices)
            {
                return [];
            }
        };
        $result = (new PriceApiPlugin($this->changes(), $resource))->aroundUpdate($storage, function (): array {
            $this->products[1]['price'] = '11.000000';
            return ['B is wrong'];
        }, [$price('A'), $price('B'), $price('gone')]);

        $this->assertSame(['B is wrong'], $result);
        $this->assertSame(['catalog.product.updated', 'catalog.product.price_changed'], $this->publisher->eventNames());
        $this->assertSame(11.0, $this->publisher->published[1]['data']['to_price']);
    }
}
