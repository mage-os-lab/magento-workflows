<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\Source\RunPeriod;

/**
 * Number of runs or errors, linked to exactly these runs. For errors, a note says how many are tried again.
 */
class RunCount extends Column
{
    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        $name = $this->getData('name');
        $isErrors = $name === 'errors';
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $item[$name . '_url'] = empty($item[$name]) ? '' : $this->getRunsUrl(
                ['workflow_id' => $item['workflow_id'], 'period' => RunPeriod::WEEK]
                    + ($isErrors ? ['status' => [WorkflowExecutionInterface::STATUS_FAILED]] : [])
            );
            if ($isErrors && !empty($item['retrying'])) {
                $item['retrying_note'] = (string) __('%1 being tried again', $item['retrying']);
                $item['retrying_url'] = $this->getRunsUrl([
                    'workflow_id' => $item['workflow_id'],
                    'status' => [RunState::RETRYING],
                ]);
            }
            $dataSource['data']['items'][$key] = $item;
        }
        return $dataSource;
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function getRunsUrl(array $filters): string
    {
        return $this->context->getUrl('mageos_workflows/execution/index', ['_query' => ['filters' => $filters]]);
    }
}
