<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model\ResourceModel\Tag;

use Magento\Framework\View\Element\UiComponent\DataProvider\SearchResult;
use MageOS\Tags\Model\RecordType;

/**
 * Tags with the number of orders, customers and products that have them
 */
class Collection extends SearchResult
{
    /**
     * @inheritDoc
     */
    protected function _initSelect()
    {
        parent::_initSelect();
        $this->addFilterToMap('tag_id', 'main_table.tag_id');
        foreach (RecordType::cases() as $type) {
            $alias = $type->value . 's';
            $uses = $this->getConnection()->select()
                ->from($this->getTable($type->getLinkTable()), ['tag_id', 'uses' => new \Zend_Db_Expr('COUNT(*)')])
                ->group('tag_id');
            $count = new \Zend_Db_Expr("COALESCE($alias.uses, 0)");
            $this->getSelect()->joinLeft([$alias => $uses], "$alias.tag_id = main_table.tag_id", [$alias => $count]);
            // @phpstan-ignore argument.type (a text would be quoted like a column)
            $this->addFilterToMap($alias, $count);
        }
    }
}
