<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Option;

use Magento\Catalog\Model\ResourceModel\Product\Attribute\CollectionFactory as ProductAttributeCollectionFactory;
use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsCatalog\Model\Attribute\WritableAttributes;

/**
 * Search-typed option source: writable catalog_product attribute codes,
 * labelled "Attribute Label (code)" so the author recognises the attribute and
 * still sees the code that gets persisted. A store's attribute set can run to
 * hundreds of rows, so product.set_attribute references it with min_chars: 0
 * and the client queries as the user types (AbstractOptionSource filters + caps).
 *
 * WritableAttributes decides what is offered, the same class that later guards
 * the write. So the picker never offers an attribute the action would refuse.
 */
class ProductAttributeOptionSource extends AbstractOptionSource
{
    public function __construct(
        private readonly ProductAttributeCollectionFactory $attributeCollectionFactory,
        private readonly WritableAttributes $attributes
    ) {
    }

    public function getCode(): string
    {
        return 'product_attributes';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $options = [];
        foreach ($this->attributeCollectionFactory->create() as $attribute) {
            $code = (string) $attribute->getAttributeCode();
            if ($code === '' || !$this->attributes->isWritable($attribute)) {
                continue;
            }
            $label = trim((string) $attribute->getFrontendLabel());
            $options[] = [
                'value' => $code,
                'label' => $label !== '' ? sprintf('%s (%s)', $label, $code) : $code,
            ];
        }
        return $options;
    }
}
