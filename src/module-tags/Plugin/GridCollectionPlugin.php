<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Plugin;

use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection as OrderGrid;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Tags\Model\TagNames;
use MageOS\Tags\Ui\TagFilter;

/**
 * Tags in the list of orders or customers, and in its export: one query per
 * page instead of a join, so sorting and counting stay as fast as before.
 */
class GridCollectionPlugin
{
    /** Not only "tags": a shop can have its own attribute with that name in the list */
    public const FIELD = 'mageos_tags';

    public function __construct(
        private readonly Tag $tag,
        private readonly TagFilter $tagFilter
    ) {
    }

    /**
     * @param string|string[] $field
     * @param mixed $condition
     */
    public function aroundAddFieldToFilter(
        SearchResult $subject,
        callable $proceed,
        $field,
        $condition = null
    ): SearchResult {
        if ($field !== self::FIELD) {
            return $proceed($field, $condition);
        }
        $this->tagFilter->apply($subject->getSelect(), 'main_table.entity_id', $this->getType($subject), $condition);

        return $subject;
    }

    /**
     * @param \Magento\Framework\DataObject[] $items
     * @return \Magento\Framework\DataObject[]
     */
    public function afterGetItems(SearchResult $subject, array $items): array
    {
        $first = reset($items);
        if (!$first || $first->hasData(self::FIELD)) {
            return $items;
        }
        $tags = $this->tag->getOfRecords($this->getType($subject), array_map('intval', array_keys($items)));
        foreach ($items as $id => $item) {
            $item->setData(self::FIELD, implode(TagNames::SEPARATOR, $tags[(int) $id] ?? []));
        }
        return $items;
    }

    private function getType(SearchResult $collection): RecordType
    {
        return $collection instanceof OrderGrid ? RecordType::Order : RecordType::Customer;
    }
}
