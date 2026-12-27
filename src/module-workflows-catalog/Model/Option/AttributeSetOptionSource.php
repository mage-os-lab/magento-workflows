<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Option;

use Magento\Catalog\Api\AttributeSetRepositoryInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use MageOS\Workflows\Model\Option\AbstractOptionSource;

/**
 * Attribute sets of products, by name.
 */
class AttributeSetOptionSource extends AbstractOptionSource
{
    public function __construct(
        private readonly AttributeSetRepositoryInterface $attributeSetRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
    }

    public function getCode(): string
    {
        return 'product_attribute_sets';
    }

    /**
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $options = [];
        foreach ($this->attributeSetRepository->getList($this->searchCriteriaBuilder->create())->getItems() as $set) {
            $options[] = [
                'value' => (string)$set->getAttributeSetId(),
                'label' => (string)$set->getAttributeSetName(),
            ];
        }
        return $options;
    }
}
