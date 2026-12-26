<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Api\Data;

use Magento\Framework\Api\SearchResultsInterface;

/**
 * Approvals found by ApprovalRepositoryInterface::getList()
 *
 * @api
 */
interface ApprovalSearchResultsInterface extends SearchResultsInterface
{
    /**
     * @return \MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface[]
     */
    public function getItems();

    /**
     * @param \MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface[] $items
     * @return $this
     */
    public function setItems(array $items);
}
