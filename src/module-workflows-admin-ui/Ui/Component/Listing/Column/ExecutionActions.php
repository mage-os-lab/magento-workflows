<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;

class ExecutionActions extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        private readonly AuthorizationInterface $authorization,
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
        $canRun = $this->authorization->isAllowed('MageOS_Workflows::manual_run');
        $canDecide = $this->authorization->isAllowed('MageOS_WorkflowsApprovals::approvals_decide');
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $state = RunState::of((string) $item['status'], $item['waiting_for'] ?? null);
            $dataSource['data']['items'][$key][$this->getData('name')] = $this->getActions(
                (int) $item['execution_id'],
                $state,
                !empty($item['current_step']),
                $canRun,
                $canDecide
            );
        }
        return $dataSource;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getActions(
        int $executionId,
        string $state,
        bool $hasStep,
        bool $canRun,
        bool $canDecide
    ): array {
        $url = fn (string $action): string => $this->urlBuilder->getUrl(
            'mageos_workflows/execution/' . $action,
            ['execution_id' => $executionId]
        );
        $actions = ['view' => [
            'href' => $url('view'),
            'label' => $state === RunState::DECISION && $canDecide ? __('Decide') : __('View'),
        ]];
        if (!$canRun) {
            return $actions;
        }
        $isOver = in_array($state, RunControl::RETRY_STATUSES, true);
        if ($hasStep && ($isOver || $state === RunState::RETRYING)) {
            $actions['resume'] = [
                'href' => $url('resume'),
                'label' => __('Try again now'),
                'confirm' => [
                    'title' => __('Try again now?'),
                    'message' => __(
                        'The run goes on at the step where it stopped, with the live version of the workflow. '
                        . 'Steps that worked aren\'t repeated.'
                    ),
                    'yes' => __('Try again now'),
                ],
                'post' => true,
            ];
        }
        if ($isOver) {
            $actions['retry'] = [
                'href' => $url('retry'),
                'label' => __('Start over'),
                'confirm' => [
                    'title' => __('Start over?'),
                    'message' => __(
                        'The workflow starts at its first step with the data of the original run. '
                        . 'Steps that worked run again, too. Emails or refunds could happen twice.'
                    ),
                    'yes' => __('Start over'),
                ],
                'post' => true,
            ];
        }
        if (in_array($state, RunState::OPEN, true)) {
            $actions['cancel'] = [
                'href' => $url('cancel'),
                'label' => __('Cancel run'),
                'confirm' => [
                    'title' => __('Cancel this run?'),
                    'message' => __('The remaining steps won\'t run. What is done already stays.'),
                    'yes' => __('Cancel the run'),
                    'no' => __('Keep it running'),
                    'danger' => true,
                ],
                'post' => true,
            ];
        }
        return $actions;
    }
}
