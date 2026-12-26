<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Unit\Stub;

use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject;

/**
 * A product with an attribute set, for actions that change single attributes.
 */
class FakeCatalogProduct extends Product
{
    /**
     * @param array<string, mixed> $values
     * @param string[] $attributeSet codes of the attributes this product has
     * @param int[] $variantIds
     */
    public function __construct(
        private int $id = 42,
        private string $sku = 'SKU-42',
        private string $type = 'simple',
        private array $values = [],
        private array $attributeSet = ['color'],
        private array $variantIds = [],
        private bool $valueIsUnique = true
    ) {
    }

    public function getId()
    {
        return $this->id;
    }

    public function getSku()
    {
        return $this->sku;
    }

    public function getName()
    {
        return 'Product ' . $this->id;
    }

    public function getTypeId()
    {
        return $this->type;
    }

    public function getData($key = '', $index = null)
    {
        return $this->values[$key] ?? null;
    }

    public function setData($key, $value = null)
    {
        $this->values[$key] = $value;
        return $this;
    }

    public function getCategoryIds()
    {
        return $this->values['category_ids'] ?? [];
    }

    public function getWebsiteIds()
    {
        return $this->values['website_ids'] ?? [];
    }

    public function formatUrlKey($str)
    {
        return trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($str)), '-');
    }

    public function getTypeInstance()
    {
        return new class($this->attributeSet, $this->variantIds) {
            public function __construct(private readonly array $attributeSet, private readonly array $variantIds)
            {
            }

            public function getSetAttributes($product): array
            {
                return array_fill_keys($this->attributeSet, new DataObject());
            }

            public function getChildrenIds($parentId, $required = true): array
            {
                return [0 => array_combine($this->variantIds, $this->variantIds)];
            }
        };
    }

    public function getResource()
    {
        return new class($this->valueIsUnique) {
            public function __construct(private readonly bool $unique)
            {
            }

            public function checkAttributeUniqueValue($attribute, $object): bool
            {
                return $this->unique;
            }
        };
    }
}
