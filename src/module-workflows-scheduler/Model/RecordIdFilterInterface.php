<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Model;

use Magento\Framework\DB\Sql\Expression;

/**
 * Lets the database find the records for a condition on something that isn't a
 * column of the record, such as its tags. Register it in di.xml as an item of
 * "idFilters" of ConditionToSearchCriteria.
 *
 * @api
 */
interface RecordIdFilterInterface
{
    /**
     * @return Expression|null a query for the IDs of all records that can match, or null when that doesn't help
     */
    public function getRecordIds(string $operator, mixed $value): ?Expression;
}
