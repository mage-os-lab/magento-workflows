<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Ui;

use Magento\Framework\DB\Select;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;

/**
 * The filter "Tags" of a list: entries that have at least one of the chosen tags
 */
class TagFilter
{
    public function __construct(
        private readonly Tag $tag
    ) {
    }

    /**
     * @param mixed $condition ['in' => [tag IDs]] or ['eq' => tag ID]
     */
    public function apply(Select $select, string $idColumn, RecordType $type, mixed $condition): void
    {
        $tagIds = is_array($condition) ? (array) reset($condition) : [$condition];
        $select->where($idColumn . ' IN (?)', $this->tag->getRecordsSelect($type, array_map('intval', $tagIds)));
    }
}
