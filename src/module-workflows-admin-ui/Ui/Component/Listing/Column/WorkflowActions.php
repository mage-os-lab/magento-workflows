<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Escaper;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

class WorkflowActions extends Column
{
    private const COLUMNS = 'mageos_workflows_listing.mageos_workflows_listing.mageos_workflows_columns';

    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly UrlInterface $urlBuilder,
        private readonly EditorUrl $editorUrl,
        private readonly AuthorizationInterface $authorization,
        private readonly Escaper $escaper,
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
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $dataSource['data']['items'][$key][$this->getData('name')] = $this->getActions(
                (int) $item['workflow_id'],
                (string) ($item['name'] ?? ''),
                (int) ($item['status'] ?? 0),
                (int) ($item['errors'] ?? 0) + (int) ($item['retrying'] ?? 0),
                !empty($item['has_draft']) && (int) ($item['version'] ?? 0) > 0
            );
        }
        return $dataSource;
    }

    /**
     * @param int $problems runs that failed or wait after an error
     * @return array<string, array<string, mixed>>
     */
    private function getActions(
        int $workflowId,
        string $workflowName,
        int $status,
        int $problems,
        bool $hasChanges
    ): array {
        $url = fn (string $path): string => $this->urlBuilder->getUrl($path, ['workflow_id' => $workflowId]);
        $canManage = $this->authorization->isAllowed('MageOS_Workflows::manage');
        $actions = [];
        $editorUrl = $this->editorUrl->get($workflowId);
        if ($editorUrl !== '') {
            $actions['edit'] = [
                'href' => $editorUrl,
                'label' => $canManage ? __('Edit') : __('View'),
            ];
        }
        if ($hasChanges && $canManage) {
            $actions['apply'] = [
                'callback' => ['provider' => self::COLUMNS . '.status', 'target' => 'apply'],
                'href' => '#',
                'label' => __('Apply changes'),
                'confirm' => [
                    'title' => __('Apply the changes?'),
                    'message' => $status === WorkflowInterface::STATUS_ENABLED
                        ? __('From now on the workflow runs with them. Runs that started before stay as they are.')
                        : __('The workflow stays off. It has them when you turn it on.'),
                    'yes' => __('Apply changes'),
                ],
            ];
        }
        $actions['runs'] = [
            'href' => $this->urlBuilder->getUrl(
                'mageos_workflows/execution/index',
                ['_query' => ['filters' => ['workflow_id' => $workflowId]]]
            ),
            'label' => __('Show runs'),
        ];
        if ($problems > 0 && $this->authorization->isAllowed('MageOS_Workflows::manual_run')) {
            $actions['retry'] = [
                'callback' => ['provider' => self::COLUMNS . '.actions', 'target' => 'retryRuns'],
                'href' => $this->urlBuilder->getUrl('mageos_workflows/execution/retryNow'),
                'label' => __('Try again now'),
                'confirm' => [
                    'title' => $problems === 1
                        ? __('Try the failed run again?')
                        : __('Try %1 failed runs again?', $problems),
                    'message' => __(
                        'Runs that wait after an error or failed in the last 7 days go on at the step where they '
                        . 'stopped, with the live version of the workflow. Steps that worked aren\'t repeated.'
                    ),
                    'yes' => __('Try again now'),
                ],
            ];
        }
        if ($status === WorkflowInterface::STATUS_SHADOW && $this->authorization->isAllowed('MageOS_Workflows::enable')) {
            $actions['stop_trial'] = [
                'callback' => ['provider' => self::COLUMNS . '.status', 'target' => 'turnOff'],
                'href' => '#',
                'label' => __('Stop the trial run'),
            ];
        }
        if (!$canManage) {
            return $actions;
        }
        return $actions + [
            'tags' => [
                'callback' => ['provider' => self::COLUMNS . '.tags', 'target' => 'edit'],
                'href' => '#',
                'label' => __('Edit tags'),
            ],
            'duplicate' => [
                'href' => $url('mageos_workflows/workflow/duplicate'),
                'label' => __('Duplicate'),
                'post' => true,
                // The grid only posts actions that have a callback or a question
                'callback' => ['provider' => self::COLUMNS . '.actions', 'target' => 'defaultCallback'],
            ],
            'export' => [
                'href' => $url('mageos_workflows/workflow/export'),
                'label' => __('Save as file'),
            ],
            'delete' => [
                'href' => $url('mageos_workflows/workflow/delete'),
                'label' => __('Delete'),
                'confirm' => [
                    // The question shows its title as HTML
                    'title' => __('Delete "%1"?', $this->escaper->escapeHtml($workflowName)),
                    'message' => __(
                        'Its versions are deleted, too, and runs that aren\'t over are canceled. What it did stays '
                        . 'in the list of runs. You can\'t undo this.'
                    ),
                    'yes' => __('Delete workflow'),
                    'danger' => true,
                    '__disableTmpl' => true,
                ],
                'post' => true,
            ],
        ];
    }
}
