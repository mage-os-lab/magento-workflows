<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;

/**
 * GET /V1/workflow-executions[/:executionId]: runs as the current user may see
 * them. Without the permission for the records of a run its context is empty.
 *
 * @api
 */
interface WorkflowExecutionReaderInterface
{
    /**
     * @param int $executionId
     * @return \MageOS\Workflows\Api\Data\WorkflowExecutionInterface
     * @throws NoSuchEntityException
     */
    public function getById(int $executionId): WorkflowExecutionInterface;

    /**
     * @param \Magento\Framework\Api\SearchCriteriaInterface $searchCriteria
     * @return \MageOS\Workflows\Api\Data\WorkflowExecutionSearchResultsInterface
     * @throws AuthorizationException when it searches in data the user may not see
     */
    public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface;
}
