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
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Ui\Component\MassAction\Filter;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;

class MassEnable extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::enable';

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly WorkflowRepositoryInterface $workflowRepository
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        $collection = $this->filter->getCollection($this->collectionFactory->create());
        $updated = 0;
        foreach ($collection->getItems() as $item) {
            $workflow = $this->workflowRepository->getById((int) $item->getId());
            $workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
            try {
                $this->workflowRepository->save($workflow);
                $updated++;
            } catch (LocalizedException $e) {
                $this->messageManager->addErrorMessage(
                    __('"%1" stays off. %2', $workflow->getName(), $e->getMessage())
                );
            }
        }

        if ($updated > 0) {
            $this->messageManager->addSuccessMessage(__('A total of %1 workflow(s) have been enabled.', $updated));
        }
        return $resultRedirect->setPath('mageos_workflows/workflow/index');
    }
}
