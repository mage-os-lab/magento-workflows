<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * Product reviews by title or author
 */
class ReviewLookup extends AbstractTableLookup
{
    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('review_detail')],
            ['review_id', 'title', 'nickname']
        );
    }

    protected function getIdField(): string
    {
        return 'review_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $connection = $this->getConnection();
        $this->whereAny($select, [
            $connection->quoteInto('main.title LIKE ?', $this->contains($query)),
            $connection->quoteInto('main.nickname LIKE ?', $this->startsWith($query)),
        ]);
    }

    protected function getLabel(array $row): string
    {
        return $row['title'] . ' (' . $row['nickname'] . ')';
    }
}
