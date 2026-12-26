<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsBlog\Model\Lookup;

use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;

/**
 * Blog posts by title or URL key
 */
class PostLookup extends AbstractTableLookup
{
    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('mageos_blog_post')],
            ['post_id', 'title']
        );
    }

    protected function getIdField(): string
    {
        return 'post_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $select->where('main.title LIKE ?', $this->contains($query))
            ->orWhere('main.url_key LIKE ?', $this->startsWith($query));
    }

    protected function getLabel(array $row): string
    {
        return (string) $row['title'];
    }
}
