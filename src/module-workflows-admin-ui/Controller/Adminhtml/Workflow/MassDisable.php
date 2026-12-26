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
use Magento\Ui\Component\MassAction\Filter;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;
use MageOS\WorkflowsAdminUi\Model\Execution\RunState;

class MassDisable extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::enable';

    public function __construct(
        Action\Context $context,
        private readonly Filter $filter,
        private readonly CollectionFactory $collectionFactory,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        /** @var Redirect $resultRedirect */
        $resultRedirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);

        $collection = $this->filter->getCollection($this->collectionFactory->create());
        $openRuns = [];
        foreach ($collection->getItems() as $item) {
            $this->lifecycle->disable((int) $item->getId());
            $openRuns[(int) $item->getId()] = array_sum($this->runControl->countOpen((int) $item->getId()));
        }

        $count = count($openRuns);
        $this->messageManager->addSuccessMessage((string) ($count === 1
            ? __('1 workflow turned off.')
            : __('%1 workflows turned off.', $count)));
        $openRuns = array_filter($openRuns);
        if ($openRuns !== []) {
            $count = array_sum($openRuns);
            $this->messageManager->addComplexNoticeMessage('mageosWorkflowsLink', [
                'text' => (string) ($count === 1
                    ? __('1 run is still waiting or running and will finish.')
                    : __('%1 runs are still waiting or running and will finish.', $count)),
                'label' => (string) __('Show or cancel'),
                'url' => $this->getUrl('mageos_workflows/execution/index', ['_query' => ['filters' => [
                    'workflow_id' => array_keys($openRuns),
                    'status' => RunState::OPEN,
                ]]]),
            ]);
        }
        return $resultRedirect->setPath('mageos_workflows/workflow/index');
    }
}
