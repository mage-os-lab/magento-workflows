<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

/**
 * Tells the REST API what a list of runs contains. Without it, the items are empty.
 *
 * @api
 */
interface WorkflowExecutionSearchResultsInterface extends SearchResultsInterface
{
    /**
     * @return \MageOS\Workflows\Api\Data\WorkflowExecutionInterface[]
     */
    public function getItems();

    /**
     * @param \MageOS\Workflows\Api\Data\WorkflowExecutionInterface[] $items
     * @return $this
     */
    public function setItems(array $items);
}
