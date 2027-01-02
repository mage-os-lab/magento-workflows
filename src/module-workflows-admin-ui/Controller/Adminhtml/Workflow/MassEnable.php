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
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;

/**
 * Turns workflows on. Changes that aren't live yet go live first.
 */
class MassEnable extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::enable';

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly WorkflowLifecycle $lifecycle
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
            $workflowId = (int) $item->getId();
            try {
                if ($this->lifecycle->hasDraft($workflowId)
                    && !$this->_authorization->isAllowed(Save::ADMIN_RESOURCE)
                ) {
                    throw new LocalizedException(__(
                        'It has changes that aren\'t live yet. '
                        . 'Ask someone who may edit workflows to apply or discard them first.'
                    ));
                }
                $this->lifecycle->apply($workflowId, true);
                $updated++;
            } catch (LocalizedException $e) {
                $this->messageManager->addErrorMessage(
                    __('"%1" stays off. %2', $item->getData('name'), $e->getMessage())
                );
            }
        }

        if ($updated > 0) {
            $this->messageManager->addSuccessMessage((string) ($updated === 1
                ? __('1 workflow turned on.')
                : __('%1 workflows turned on.', $updated)));
        }
        return $resultRedirect->setPath('mageos_workflows/workflow/index');
    }
}
