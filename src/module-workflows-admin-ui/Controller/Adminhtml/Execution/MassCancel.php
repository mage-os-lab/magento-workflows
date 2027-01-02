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
use Magento\Ui\Component\MassAction\Filter;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\ResourceModel\WorkflowExecution\CollectionFactory;

class MassCancel extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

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
        $collection = $this->filter->getCollection($this->collectionFactory->create());
        $selected = $collection->getSize();
        $collection->addFieldToFilter('status', ['in' => RunControl::OPEN_STATUSES]);
        $cancelled = $this->runControl->cancelMany($collection->getAllIds());
        if ($cancelled > 0) {
            $this->messageManager->addSuccessMessage(
                (string) ($cancelled === 1 ? __('1 run canceled.') : __('%1 runs canceled.', $cancelled))
            );
        }
        $ended = $selected - $cancelled;
        if ($ended > 0) {
            $this->messageManager->addNoticeMessage((string) match (true) {
                $selected === 1 => __('This run has already ended, so there was nothing to cancel.'),
                $cancelled === 0 => __('These runs have already ended, so there was nothing to cancel.'),
                $ended === 1 => __('1 run had already ended.'),
                default => __('%1 runs had already ended.', $ended),
            });
        }

        return $this->resultRedirectFactory->create()->setRefererUrl();
    }
}
