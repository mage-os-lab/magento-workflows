<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use Magento\Framework\Api\Filter;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\WorkflowsAdminUi\Model\ResourceModel\WorkflowExecution\Grid\Collection;
use MageOS\WorkflowsAdminUi\Model\Source\ExecutionStatus;

/**
 * Leaves out skipped runs unless someone asks for them: every order skips most workflows.
 * The list says how many are missing.
 */
class RunsDataProvider extends ListingDataProvider
{
    private bool $isSkippedHidden = true;

    /**
     * @inheritDoc
     */
    public function addFilter(Filter $filter)
    {
        $isSwitch = $filter->getField() === 'skipped';
        if ($isSwitch || $filter->getField() === 'status') {
            $this->isSkippedHidden = false;
        }
        if (!$isSwitch) {
            parent::addFilter($filter);
        }
    }

    /**
     * @inheritDoc
     */
    public function getSearchResult()
    {
        /** @var Collection $runs */
        $runs = parent::getSearchResult();
        if ($this->isSkippedHidden) {
            $states = array_column((new ExecutionStatus())->toOptionArray(), 'value');
            $runs->addFieldToFilter('status', [
                'in' => array_values(array_diff($states, [WorkflowExecutionInterface::STATUS_SKIPPED])),
            ]);
        }
        return $runs;
    }

    /**
     * @inheritDoc
     *
     * @return array<int|string, mixed>
     */
    public function getData()
    {
        $data = parent::getData();
        if (!$this->isSkippedHidden) {
            return $data + ['skippedHidden' => 0];
        }
        /** @var Collection $runs */
        $runs = parent::getSearchResult();
        $runs->addFieldToFilter('status', ['eq' => WorkflowExecutionInterface::STATUS_SKIPPED]);

        return $data + ['skippedHidden' => $runs->getSize()];
    }
}
