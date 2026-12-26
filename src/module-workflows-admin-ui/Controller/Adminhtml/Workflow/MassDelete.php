<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Ui\Component\MassAction\Filter;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;

class MassDelete extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly WorkflowRepositoryInterface $workflowRepository
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $workflowIds = $this->filter->getCollection($this->collectionFactory->create())->getAllIds();
        foreach ($workflowIds as $workflowId) {
            $this->workflowRepository->deleteById((int) $workflowId);
        }
        $this->messageManager->addSuccessMessage((string) (count($workflowIds) === 1
            ? __('1 workflow deleted.')
            : __('%1 workflows deleted.', count($workflowIds))));

        return $this->resultRedirectFactory->create()->setPath('*/*/index');
    }
}
