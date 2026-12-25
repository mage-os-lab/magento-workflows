<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Webapi;

use Magento\Framework\Api\SearchCriteriaInterface;
use Magento\Framework\Api\SearchResultsInterface;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\Exception\AuthorizationException;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowExecutionReaderInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Lookup\RecordAccess;

/**
 * Runs for the REST API. The engine needs them complete, so this isn't part of
 * the repository.
 */
class WorkflowExecutionReader implements WorkflowExecutionReaderInterface
{
    /** Columns with data of the records, also when written with the name of the table */
    private const HIDDEN_FIELDS = '/context|condition_checks/i';

    public function __construct(
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly RunAccess $runAccess,
        private readonly RecordAccess $recordAccess
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getById(int $executionId): WorkflowExecutionInterface
    {
        return $this->hideRecords($this->executionRepository->getById($executionId));
    }

    /**
     * @inheritDoc
     */
    public function getList(SearchCriteriaInterface $searchCriteria): SearchResultsInterface
    {
        $fields = array_map(
            static fn (SortOrder $order): string => (string) $order->getField(),
            $searchCriteria->getSortOrders() ?? []
        );
        foreach ($searchCriteria->getFilterGroups() ?? [] as $group) {
            foreach ($group->getFilters() ?? [] as $filter) {
                $fields[] = (string) $filter->getField();
            }
        }
        if (preg_grep(self::HIDDEN_FIELDS, $fields) !== [] && !$this->recordAccess->isEverythingAllowed()) {
            // The number of results would tell what is in them
            throw new AuthorizationException(__('You don\'t have permission to see these records.'));
        }
        $results = $this->executionRepository->getList($searchCriteria);

        return $results->setItems(array_map([$this, 'hideRecords'], $results->getItems()));
    }

    private function hideRecords(WorkflowExecutionInterface $execution): WorkflowExecutionInterface
    {
        return $this->runAccess->isAllowed($execution) ? $execution : (clone $execution)->setContext(null);
    }
}
