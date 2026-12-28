<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsInventory\Model\Search;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type;
use Magento\CatalogInventory\Api\StockConfigurationInterface;
use Magento\Eav\Model\Config as EavConfig;
use Magento\Eav\Model\Entity\AbstractEntity;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Store\Model\System\Store as StoreOptions;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

/**
 * The stock of each product, per source when the shop has several sources
 */
class StockSource extends RecordSource
{
    /** @var array<string, string>|null code => name */
    private ?array $sourceNames = null;

    public function __construct(
        private readonly EavConfig $eavConfig,
        private readonly ResourceConnection $resourceConnection,
        private readonly ModuleManager $moduleManager,
        private readonly Type $productType,
        private readonly StoreOptions $storeOptions,
        private readonly StockConfigurationInterface $stockConfiguration
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Stock');
    }

    public function getDescription(): string
    {
        return (string) __(
            'Finds products by quantity, with name and SKU. '
            . 'Products with variants are left out, only the variants have a stock.'
        );
    }

    public function getRecordType(): string
    {
        return 'stock_item';
    }

    public function getTable(): string
    {
        return $this->hasSources() ? 'inventory_source_item' : 'cataloginventory_stock_item';
    }

    public function getIdColumn(): string
    {
        return $this->hasSources() ? 'source_item_id' : 'item_id';
    }

    public function getAclResource(): string
    {
        return 'Magento_Catalog::products';
    }

    public function getScopeFields(): array
    {
        return ['website' => 'website_ids'];
    }

    /**
     * Magento keeps a row with the quantity 0 for products with variants, sets and bundles
     */
    public function getFilter(): ?string
    {
        return "product.type_id IN ('" . implode("', '", array_map(
            'addslashes',
            array_keys($this->stockConfiguration->getIsQtyTypeIds(true))
        )) . "')";
    }

    public function getFields(): array
    {
        $hasSources = $this->hasSources();
        $fields = [
            'quantity' => Field::number((string) __('Quantity'), $hasSources ? 'main.quantity' : 'main.qty'),
            'is_in_stock' => Field::boolean((string) __('In Stock'), $hasSources ? 'main.status' : 'main.is_in_stock'),
            'sku' => Field::text((string) __('SKU'), $hasSources ? 'main.sku' : 'product.sku'),
            'product_id' => Field::number(
                (string) __('Product ID'),
                $hasSources ? 'product.entity_id' : 'main.product_id'
            ),
            'product_name' => Field::text((string) __('Product Name'), 'name.value'),
            'type_id' => Field::select(
                (string) __('Product Type'),
                'product.type_id',
                fn (): array => $this->productType->toOptionArray()
            ),
            'website_ids' => Field::related(
                (string) __('Website of the Product'),
                'product.entity_id',
                'catalog_product_website',
                'product_id',
                'website_id',
                fn (): array => $this->storeOptions->getWebsiteValuesForForm()
            ),
        ];
        if ($hasSources) {
            $fields['source_code'] = Field::select(
                (string) __('Inventory Source'),
                'main.source_code',
                $this->getSourceNames(...)
            );
            // In a shop with a single source, it would only be a column that says the same in each row
            if (count($this->getSourceNames()) > 1) {
                $fields['source_name'] = Field::text((string) __('Source'), 'source.name');
            }
        }
        return $fields;
    }

    public function getJoins(): array
    {
        $name = $this->eavConfig->getAttribute(Product::ENTITY, 'name');
        /** @var AbstractEntity $entity */
        $entity = $this->eavConfig->getEntityType(Product::ENTITY)->getEntity();
        $link = (string) $entity->getLinkField();
        return [
            'product' => [
                'catalog_product_entity',
                $this->hasSources() ? 'product.sku = main.sku' : 'product.entity_id = main.product_id',
            ],
            'name' => [
                (string) $name->getBackendTable(),
                "name.$link = product.$link AND name.store_id = 0 AND name.attribute_id = "
                    . (int) $name->getAttributeId(),
            ],
            'source' => ['inventory_source', 'source.source_code = main.source_code'],
        ];
    }

    public function hasSources(): bool
    {
        return $this->moduleManager->isEnabled('Magento_Inventory');
    }

    /**
     * @return array<string, string>
     */
    public function getSourceNames(): array
    {
        $connection = $this->resourceConnection->getConnection();
        return $this->sourceNames ??= $connection->fetchPairs($connection->select()->from(
            $this->resourceConnection->getTableName('inventory_source'),
            ['source_code', 'name']
        ));
    }
}
