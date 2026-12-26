<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Execution;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;
use Magento\Ui\DataProvider\AbstractDataProvider;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Execution\RunControl;

/**
 * Starts a workflow for the orders, customers or products selected in their grid.
 */
class MassStart extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

    private const MAX_RECORDS = 50;

    private const GRIDS = [
        'sales_order_grid' => 'sales_order',
        'customer_listing' => 'customer',
        'product_listing' => 'catalog_product',
    ];

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create();
        $workflowId = (int) $this->getRequest()->getParam('workflow_id');
        try {
            $entityIds = $this->getSelectedIds($workflowId);
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
            return $redirect->setRefererUrl();
        }

        ['started' => $started, 'refused' => $refused] = $this->runControl->startForAll($workflowId, $entityIds);
        foreach ($refused as $reason) {
            $this->messageManager->addWarningMessage($reason);
        }
        if ($started === 0) {
            return $redirect->setRefererUrl();
        }
        $this->messageManager->addSuccessMessage((string) ($started === 1
            ? __('The run starts in a moment. Here you see how it goes.')
            : __('%1 runs start in a moment. Here you see how they go.', $started)));

        return $redirect->setPath(
            'mageos_workflows/execution/index',
            ['_query' => ['filters[workflow_id]' => $workflowId]]
        );
    }

    /**
     * @return int[]
     * @throws LocalizedException
     */
    private function getSelectedIds(int $workflowId): array
    {
        $request = $this->getRequest();
        $entityType = self::GRIDS[(string) $request->getParam('namespace')] ?? null;
        if ($entityType === null || $this->workflowRepository->getById($workflowId)->getEntityType() !== $entityType) {
            throw new LocalizedException(__('This workflow can\'t run for the selected entries.'));
        }

        $selected = $request->getParam(Filter::SELECTED_PARAM);
        // "Select all" sends what is not selected instead, so the grid has to look it up
        $ids = is_array($selected) && $selected !== [] ? $selected : $this->loadIds();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            throw new LocalizedException(__('Select at least one entry.'));
        }
        if (count($ids) > self::MAX_RECORDS) {
            throw new LocalizedException(__('Select up to %1 entries at a time.', self::MAX_RECORDS));
        }
        return $ids;
    }

    /**
     * All that match the filters and search of the grid, except those that were unticked. One
     * more than allowed is enough to know that there are too many.
     *
     * @return array<int, int|string>
     * @throws LocalizedException
     */
    private function loadIds(): array
    {
        $grid = $this->filter->getComponent();
        $this->filter->prepareComponent($grid);
        $this->filter->applySelectionOnTargetProvider();
        $provider = $grid->getContext()->getDataProvider();
        $provider->setLimit(1, self::MAX_RECORDS + 1);
        $items = $provider instanceof AbstractDataProvider
            ? $provider->getCollection()->getItems()
            : $provider->getSearchResult()->getItems();

        return array_map(static fn ($item) => $item->getId(), array_values($items));
    }
}
