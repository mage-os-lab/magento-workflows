<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Ui\DataProvider;

use Magento\Framework\Data\Collection;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Ui\DataProvider\AddFieldToCollectionInterface;
use Magento\Ui\DataProvider\AddFilterToCollectionInterface;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Ui\TagFilter;

/**
 * The filter "Tags" in the list of products. The column is not an attribute,
 * ProductTagsModifier adds its values.
 */
class AddTagFilterToProducts implements AddFilterToCollectionInterface, AddFieldToCollectionInterface
{
    public function __construct(
        private readonly TagFilter $tagFilter
    ) {
    }

    /**
     * @inheritDoc
     */
    public function addFilter(Collection $collection, $field, $condition = null)
    {
        if ($collection instanceof AbstractDb) {
            $this->tagFilter->apply($collection->getSelect(), 'e.entity_id', RecordType::Product, $condition);
        }
    }

    /**
     * @inheritDoc
     */
    public function addField(Collection $collection, $field, $alias = null)
    {
        // Nothing to select
    }
}
