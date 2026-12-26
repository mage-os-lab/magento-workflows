<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Option;

use Magento\Catalog\Model\ResourceModel\Category\Attribute\CollectionFactory;
use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsCatalog\Model\Attribute\WritableAttributes;

/**
 * Category attributes that category.set_attribute accepts.
 */
class CategoryAttributeOptionSource extends AbstractOptionSource
{
    public function __construct(
        private readonly CollectionFactory $attributeCollectionFactory,
        private readonly WritableAttributes $attributes
    ) {
    }

    public function getCode(): string
    {
        return 'category_attributes';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $options = [];
        foreach ($this->attributeCollectionFactory->create() as $attribute) {
            if ($this->attributes->isWritable($attribute)) {
                $code = (string)$attribute->getAttributeCode();
                $label = trim((string)$attribute->getFrontendLabel());
                $options[] = ['value' => $code, 'label' => $label !== '' ? $label . ' (' . $code . ')' : $code];
            }
        }
        return $options;
    }
}
