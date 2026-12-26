<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Search;

use Magento\Catalog\Model\Category;
use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Model\Search\EavFields;
use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;

class CategorySource extends RecordSource
{
    public function __construct(
        private readonly EavFields $eavFields,
        private readonly CategoryOptions $categoryOptions,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Categories');
    }

    public function getDescription(): string
    {
        return (string) __('Finds categories, for example empty ones.');
    }

    public function getRecordType(): string
    {
        return 'catalog_category';
    }

    public function getTable(): string
    {
        return 'catalog_category_entity';
    }

    public function getAclResource(): string
    {
        return 'Magento_Catalog::categories';
    }

    /**
     * Without the invisible root of all categories
     */
    public function getFilter(): ?string
    {
        return 'main.level > 0';
    }

    public function getFields(): array
    {
        $products = $this->resourceConnection->getTableName('catalog_category_product');
        return [
            'entity_id' => Field::number((string) __('Category ID'), 'main.entity_id'),
            'parent_id' => Field::select(
                (string) __('Parent Category'),
                'main.parent_id',
                fn (): array => $this->categoryOptions->toOptionArray()
            ),
            'level' => Field::number((string) __('Level'), 'main.level'),
            'position' => Field::number((string) __('Position'), 'main.position'),
            'path' => Field::text((string) __('Path'), 'main.path'),
            'children_count' => Field::number((string) __('Number of Subcategories'), 'main.children_count'),
            'product_count' => Field::number(
                (string) __('Number of Products'),
                "(SELECT COUNT(*) FROM $products AS assigned WHERE assigned.category_id = main.entity_id)"
            ),
            'created_at' => Field::date((string) __('Created'), 'main.created_at'),
            'updated_at' => Field::date((string) __('Last Change'), 'main.updated_at'),
        ] + $this->eavFields->getFields(
            Category::ENTITY,
            ['name', 'is_active', 'url_key', 'url_path', 'include_in_menu', 'display_mode']
        );
    }

    public function getJoins(): array
    {
        return $this->eavFields->getJoins(Category::ENTITY);
    }

    public function complete(array $records): array
    {
        return $this->eavFields->complete(Category::ENTITY, $records, $this->getFields());
    }
}
