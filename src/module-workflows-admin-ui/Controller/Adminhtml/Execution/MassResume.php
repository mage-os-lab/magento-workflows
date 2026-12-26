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
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\ResourceModel\WorkflowExecution\CollectionFactory;

/**
 * Goes on with the selected failed or cancelled runs where they stopped.
 */
class MassResume extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

    private const MAX_RUNS = 200;

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $redirect = $this->resultRedirectFactory->create()->setRefererUrl();
        $executionIds = $this->filter->getCollection($this->collectionFactory->create())->getAllIds();
        if (count($executionIds) > self::MAX_RUNS) {
            $this->messageManager->addErrorMessage(__('Select up to %1 runs at a time.', self::MAX_RUNS));
            return $redirect;
        }

        $continued = 0;
        $refused = [];
        foreach ($executionIds as $executionId) {
            try {
                $continued += (int) $this->runControl->continue((int) $executionId);
            } catch (LocalizedException $e) {
                $refused[$e->getMessage()][] = $executionId;
            }
        }
        if ($continued > 0) {
            $this->messageManager->addSuccessMessage((string) ($continued === 1
                ? __('1 run goes on where it stopped.')
                : __('%1 runs go on where they stopped.', $continued)));
        }
        foreach ($refused as $reason => $ids) {
            $this->messageManager->addWarningMessage((string) (count($ids) === 1
                ? __('1 run left out: %1', $reason)
                : __('%1 runs left out: %2', count($ids), $reason)));
        }
        return $redirect;
    }
}
