<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

/**
 * Tells the REST API what a list of workflows contains. Without it, the items are empty.
 *
 * @api
 */
interface WorkflowSearchResultsInterface extends SearchResultsInterface
{
    /**
     * @return \MageOS\Workflows\Api\Data\WorkflowInterface[]
     */
    public function getItems();

    /**
     * @param \MageOS\Workflows\Api\Data\WorkflowInterface[] $items
     * @return $this
     */
    public function setItems(array $items);
}
