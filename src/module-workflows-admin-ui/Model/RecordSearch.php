<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use Magento\Framework\DB\Adapter\AdapterInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;

/**
 * Finds the rows of a list by order number, email, SKU and whatever else identifies the
 * record they are about.
 */
class RecordSearch
{
    /** @var array<string, array<string, int[]>> search text => entity type => IDs, a list asks for its rows and numbers */
    private array $found = [];

    public function __construct(
        private readonly EntityLookupPool $lookupPool
    ) {
    }

    /**
     * @param string $like as made by ListingDataProvider: escaped and wrapped for LIKE
     * @return string SQL for the columns entity_type and entity_id, '' when nothing was found
     */
    public function getSql(AdapterInterface $connection, string $like, string $table): string
    {
        $where = [];
        $this->found[$like] ??= $this->lookupPool->findIds(stripcslashes(substr($like, 1, -1)));
        foreach ($this->found[$like] as $entityType => $ids) {
            $where[] = $connection->quoteInto('(' . $table . '.entity_type = ?', $entityType)
                . $connection->quoteInto(' AND ' . $table . '.entity_id IN (?))', $ids);
        }
        return implode(' OR ', $where);
    }
}
