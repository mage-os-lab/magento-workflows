<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Search;

use MageOS\Workflows\Model\Product\Pictures;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Search\EavFields;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\ResourceModel\Entity\Attribute\Set\CollectionFactory as AttributeSetCollectionFactory;
use Magento\Store\Model\System\Store as StoreOptions;

class ProductSource extends RecordSource
{
    private const RESULT_ATTRIBUTES = [
        'name', 'status', 'visibility', 'price', 'special_price', 'special_from_date', 'special_to_date', 'cost',
        'weight', 'url_key', 'news_from_date', 'news_to_date',
    ];

    public function __construct(
        private readonly EavFields $eavFields,
        private readonly EavConfig $eavConfig,
        private readonly CategoryOptions $categoryOptions,
        private readonly AttributeSetCollectionFactory $attributeSetCollectionFactory,
        private readonly Type $productType,
        private readonly StoreOptions $storeOptions,
        private readonly Pictures $pictures,
        private readonly StockConfigurationInterface $stockConfiguration
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Products');
    }

    public function getDescription(): string
    {
        return (string) __(
            'Finds products by price, category, tag or any attribute. '
            . 'Gives you name, SKU and more of each.'
        );
    }

    public function getRecordType(): string
    {
        return HydrationProviderInterface::TYPE_PRODUCT;
    }

    public function getTable(): string
    {
        return 'catalog_product_entity';
    }

    public function getAclResource(): string
    {
        return 'Magento_Catalog::products';
    }

    public function getScopeFields(): array
    {
        return ['website' => 'website_ids'];
    }

    public function getFields(): array
    {
        $attributes = $this->eavFields->getFields(
            Product::ENTITY,
            self::RESULT_ATTRIBUTES,
            ['quantity_and_stock_status']
        );
        // The product form calls it "Enable Product"
        if (isset($attributes['status'])) {
            $attributes['status'] = $attributes['status']->labeled((string) __('Status'));
        }
        return [
            'entity_id' => Field::number((string) __('Product ID'), 'main.entity_id'),
            'sku' => Field::text((string) __('SKU'), 'main.sku'),
            'type_id' => Field::select(
                (string) __('Product Type'),
                'main.type_id',
                fn (): array => $this->productType->toOptionArray()
            ),
            'attribute_set_id' => Field::select(
                (string) __('Attribute Set'),
                'main.attribute_set_id',
                fn (): array => $this->attributeSetCollectionFactory->create()
                    ->setEntityTypeFilter((int) $this->eavConfig->getEntityType(Product::ENTITY)->getId())
                    ->toOptionArray()
            ),
            'category_ids' => Field::related(
                (string) __('Category'),
                'main.entity_id',
                'catalog_category_product',
                'product_id',
                'category_id',
                fn (): array => $this->categoryOptions->toOptionArray()
            ),
            'website_ids' => Field::related(
                (string) __('Website'),
                'main.entity_id',
                'catalog_product_website',
                'product_id',
                'website_id',
                fn (): array => $this->storeOptions->getWebsiteValuesForForm()
            ),
            'qty' => Field::number((string) __('Stock Quantity'), 'stock.qty'),
            'is_in_stock' => Field::boolean((string) __('In Stock'), 'stock.is_in_stock'),
            // Without it the quantity means nothing, usually it is 0
            'manage_stock' => Field::boolean(
                (string) __('Manage Stock'),
                'IF(stock.use_config_manage_stock = 1, ' . (int) $this->stockConfiguration->getManageStock()
                . ', stock.manage_stock)'
            )->onlySearch(),
            'image_url' => Field::text((string) __('Picture'), '')->addedLater()->onlyResult(),
            'created_at' => Field::date((string) __('Created'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
        ] + $attributes;
    }

    public function getJoins(): array
    {
        return ['stock' => [
            'cataloginventory_stock_item',
            'stock.product_id = main.entity_id AND stock.stock_id = 1',
        ]] + $this->eavFields->getJoins(Product::ENTITY);
    }

    public function complete(array $records): array
    {
        $records = $this->eavFields->complete(Product::ENTITY, $records, $this->getFields());
        foreach ($this->pictures->getUrls(array_keys($records)) as $id => $url) {
            $records[$id]['image_url'] = $url;
        }
        return $records;
    }
}
