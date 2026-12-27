<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Stub;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Eav\Api\AttributeRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCatalog\Model\Attribute\DateParser;
use MageOS\WorkflowsCatalog\Model\Attribute\ValueParser;
use MageOS\WorkflowsCatalog\Model\Attribute\WritableAttributes;
use MageOS\WorkflowsCatalog\Model\Product\ProductWriter;
use MageOS\WorkflowsCatalog\Model\Product\ProductTarget;

/**
 * Everything a product action needs, without a shop.
 */
class CatalogFixture
{
    public object $writer;
    public StubStores $stores;

    /**
     * @param FakeCatalogProduct[] $products
     * @param FakeAttribute[] $attributes
     */
    public function __construct(
        private readonly array $products = [],
        private readonly array $attributes = []
    ) {
        $this->stores = new StubStores();
        $this->writer = new class extends ProductWriter {
            /** @var array<int, array{0: string[], 1: array<string, mixed>, 2: int}> SKUs, values, store */
            public array $writes = [];
            public ?\Exception $error = null;
            public bool $hasOwnValue = true;
            /** @var array<int, array{0: int[], 1: int[]}> added, removed */
            public array $websiteChanges = [];

            public function __construct()
            {
            }

            public function write(array $products, array $values, int $storeId): void
            {
                if ($this->error !== null) {
                    throw $this->error;
                }
                $this->writes[] = [array_map(static fn ($p): string => $p->getSku(), $products), $values, $storeId];
            }

            public function changeWebsites($product, array $add, array $remove): void
            {
                $this->websiteChanges[] = [$add, $remove];
            }

            public function refresh(array $products): void
            {
            }

            public function clear($product, $attribute, int $storeId): bool
            {
                if ($this->hasOwnValue) {
                    $this->writes[] = [[$product->getSku()], [$attribute->getAttributeCode() => null], $storeId];
                }
                return $this->hasOwnValue;
            }
        };
    }

    /**
     * The list of refused attributes as di.xml ships it, so the tests can't drift from it
     *
     * @return string[]
     */
    public static function shippedDenylist(string $name = 'ProductAttributes'): array
    {
        $xml = simplexml_load_file(dirname(__DIR__, 3) . '/etc/di.xml');
        $items = $xml->xpath(
            '//virtualType[@name="MageOS\WorkflowsCatalog\Model\Attribute\\' . $name . '"]'
            . '//argument[@name="deniedAttributes"]/item'
        );
        return array_map('strval', $items);
    }

    public function writableAttributes(string $denylist = 'ProductAttributes'): WritableAttributes
    {
        $repository = new class($this->attributes) implements AttributeRepositoryInterface {
            public function __construct(private readonly array $attributes)
            {
            }

            public function get($entityTypeCode, $attributeCode)
            {
                foreach ($this->attributes as $attribute) {
                    if ($attribute->getAttributeCode() === $attributeCode) {
                        return $attribute;
                    }
                }
                throw NoSuchEntityException::singleField('attribute_code', $attributeCode);
            }

            public function save($attribute)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function getList($entityTypeCode, $searchCriteria)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function delete($attribute)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function deleteById($attributeId)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        return new WritableAttributes($repository, 'any', self::shippedDenylist($denylist));
    }

    public function dateParser(): DateParser
    {
        return new DateParser(new class implements TimezoneInterface {
            public function getConfigTimezone($scopeType = null, $scopeCode = null): string
            {
                return 'Europe/Berlin';
            }
            public function getDefaultTimezonePath()
            {
            }
            public function getDefaultTimezone()
            {
            }
            public function getDateFormat($type = \IntlDateFormatter::SHORT)
            {
            }
            public function getDateFormatWithLongYear()
            {
            }
            public function getTimeFormat($type = null)
            {
            }
            public function getDateTimeFormat($type)
            {
            }
            public function date($date = null, $locale = null, $useTimezone = true, $includeTime = true)
            {
            }
            public function scopeDate($scope = null, $date = null, $includeTime = false)
            {
            }
            public function scopeTimeStamp($scope = null)
            {
            }
            public function formatDate($date = null, $format = \IntlDateFormatter::SHORT, $showTime = false)
            {
            }
            public function isScopeDateInInterval($scope, $dateFrom = null, $dateTo = null)
            {
            }
            public function formatDateTime(
                $date,
                $dateType = \IntlDateFormatter::SHORT,
                $timeType = \IntlDateFormatter::SHORT,
                $locale = null,
                $timezone = null,
                $pattern = null
            ) {
            }
            public function convertConfigTimeToUtc($date, $format = 'Y-m-d H:i:s')
            {
            }
        });
    }

    public function valueParser(): ValueParser
    {
        return new ValueParser($this->dateParser());
    }

    public function productRepository(): ProductRepositoryInterface
    {
        return new class($this->products) implements ProductRepositoryInterface {
            /** @var string[] */
            public array $deleted = [];

            public function __construct(private readonly array $products)
            {
            }

            public function get($sku, $editMode = false, $storeId = null, $forceReload = false)
            {
                return $this->find(static fn ($product): bool => $product->getSku() === $sku);
            }

            public function getById($productId, $editMode = false, $storeId = null, $forceReload = false)
            {
                return $this->find(static fn ($product): bool => $product->getId() === $productId);
            }

            private function find(callable $matches): object
            {
                foreach ($this->products as $product) {
                    if ($matches($product) && !in_array($product->getSku(), $this->deleted, true)) {
                        return $product;
                    }
                }
                throw new NoSuchEntityException(__('No such product'));
            }

            public function save($product, $saveOptions = false)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function delete($product)
            {
                $this->deleted[] = $product->getSku();
                return true;
            }

            public function deleteById($sku)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function getList($searchCriteria)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
    }

    public function productTarget(): ProductTarget
    {
        return new ProductTarget($this->productRepository(), self::loopItems());
    }

    public static function loopItems(): LoopItems
    {
        return new LoopItems(new StubScopeConfig());
    }

    public function storeScope(): StoreScope
    {
        return new StoreScope($this->stores);
    }

    public static function ctx(int $entityId = 42, int $storeId = 0, string $entityType = 'catalog_product'): ExecutionContext
    {
        return new ExecutionContext(
            new WorkflowExecutionStub(entityId: $entityId, storeId: $storeId),
            [],
            [],
            ['id' => 1, 'name' => 'Test', 'entity_type' => $entityType]
        );
    }
}
