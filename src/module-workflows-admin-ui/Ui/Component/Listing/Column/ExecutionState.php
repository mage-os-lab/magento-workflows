<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\Source\ExecutionStatus;

/**
 * Status of a run in colour: "state" is the code for the colour, "state_label" the word.
 * "note" is for the column next to it, what happened in one line.
 */
class ExecutionState extends Column
{
    /**
     * @param mixed[] $components
     * @param mixed[] $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly RunSummary $runSummary,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        $items = $dataSource['data']['items'] ?? [];
        $summaries = $this->runSummary->get(array_map('intval', array_column($items, 'execution_id')));
        foreach ($items as $key => $item) {
            $summary = $summaries[(int) $item['execution_id']] ?? ['level' => null, 'text' => ''];
            $state = RunState::of((string) $item['status'], $item['waiting_for'] ?? null, $summary['level']);
            $dataSource['data']['items'][$key] = [
                'state' => $state,
                'state_label' => ExecutionStatus::getLabel($state),
                'note' => $summary['text'],
            ] + $item;
        }
        return $dataSource;
    }
}
