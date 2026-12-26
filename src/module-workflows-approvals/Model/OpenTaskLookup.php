<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Framework\Api\SearchCriteriaBuilder;
use MageOS\WorkflowsApprovals\Api\ApprovalRepositoryInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * The open approval of the step where a run waits. There is none when it waits
 * for something else, or when somebody has decided already.
 */
class OpenTaskLookup
{
    public function __construct(
        private readonly ApprovalRepositoryInterface $approvalRepository,
        private readonly SearchCriteriaBuilder $searchCriteriaBuilder
    ) {
    }

    public function findOpenTask(int $executionId, string $stepKey): ?ApprovalInterface
    {
        $this->searchCriteriaBuilder->addFilter(ApprovalInterface::EXECUTION_ID, $executionId);
        $this->searchCriteriaBuilder->addFilter(ApprovalInterface::STEP_KEY, $stepKey);
        $this->searchCriteriaBuilder->addFilter(ApprovalInterface::STATUS, ApprovalInterface::STATUS_OPEN);
        $criteria = $this->searchCriteriaBuilder->create();

        $results = $this->approvalRepository->getList($criteria)->getItems();
        return reset($results) ?: null; // by ID, so there may be no 0
    }
}
